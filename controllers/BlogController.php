<?php

declare(strict_types=1);

namespace Osmium\Services\Blog\Controllers;

use Osmium\Core\Config;
use Osmium\Core\Library\OsmiumPDO;
use Osmium\Modules\Admin\Core\AdminController;
use Osmium\Modules\Admin\Services\AdminPages;
use Osmium\Services\Blog\Models\BlogBin;
use Osmium\Services\Blog\Models\BlogDraft;
use Osmium\Services\Blog\Models\BlogHtml;
use Osmium\Services\Blog\Models\BlogImages;
use Osmium\Services\Blog\Models\BlogPost;
use Osmium\Services\Blog\Models\BlogSettings;

/**
 * Blog admin - posts list, the editor, and the AJAX actions behind them.
 *
 * Every post is also an ordinary pages row at blog/<slug> (title, meta description and url live there),
 * so the page, its sitemap entry and its redirects work like any other page. See BlogClaim for how
 * the public request finds the post again.
 *
 * Routes:
 *   - index()  → /admin/blog/
 *   - edit()   → /admin/blog/edit/?id=N   (no id: a new post)
 *   - action() → /admin/blog/action/      (save, delete, link_targets, upload_image)
 */
class BlogController extends AdminController
{
    private const RECORD_TYPE = 'blog_post';

    public function index(): void
    {
        $posts = (new BlogPost($this->database()))->listAll();

        $this->data['admin']['isAdmin'] = $this->isAdmin();
        $this->data['admin']['posts'] = \array_map($this->formatPost(...), $posts);
        $this->data['admin']['recentPosts'] = \array_map($this->formatRecentPost(...), (new BlogPost($this->database()))->listRecent());
        $this->data['admin']['deletedPosts'] = \array_map($this->formatPost(...), (new BlogPost($this->database()))->listDeleted());
        $this->data['admin']['redirectTargets'] = $this->linkTargets();
        $this->data['admin']['lists'] = require __DIR__ . '/../lists/posts.php';
        $this->data['admin']['activeEditors'] = $this->activeEditors(self::RECORD_TYPE);

        $this->setView('blog/index.phtml');
    }

    public function add(): void
    {
        $this->osmium->clearStashedQuerystring();
        $this->prepareFormData(model: new BlogPost($this->database()), id: 0, post: null);
        $this->setView('blog/add.phtml');
    }

    public function edit(): void
    {
        $model = new BlogPost($this->database());

        $id = (int) $this->osmium->getStashedParam(key: 'id', default: 0); // Core moves query params out of $_GET
        $this->osmium->clearStashedQuerystring();
        $post = $id ? $model->getById($id) : null;
        if (!$post) $this->redirect('blog/');

        $this->openRecord(recordType: self::RECORD_TYPE, recordId: $id);
        $this->prepareFormData(model: $model, id: $id, post: $post);
        $this->setView('blog/edit.phtml');
    }

    /** @param array<string, mixed>|null $post */
    private function prepareFormData(BlogPost $model, int $id, ?array $post): void
    {
        $slug = $post ? \substr($post['url'], \strlen(BlogSettings::indexSlug() . '/')) : '';
        $this->data['admin']['post'] = [
            'id' => $id,
            'title' => $post['title'] ?? '',
            'slug' => $slug,
            'addressPrefix' => '/' . BlogSettings::indexSlug() . '/',
            'description' => $post['description'] ?? '',
            'excerpt' => $post['excerpt'] ?? '',
            'linkText' => $post['link_text'] ?? '',
            'heroImage' => $post['hero_image'] ?? '',
            'socialImage' => $post['social_image'] ?? '',
            'heroPreview' => $this->previewUrl($post['hero_image'] ?? ''),
            'socialPreview' => $this->previewUrl($post['social_image'] ?? ''),
            'body' => $post['body'] ?? '',
            'authorUserId' => (int) ($post['author_user_id'] ?? (BlogSettings::get()['defaultAuthorId'] ?: $this->getCurrentUserId())),
            'isPublished' => (bool) ($post['is_published'] ?? false),
            'publishedAt' => isset($post['published_at']) ? \date('Y-m-d\TH:i', \strtotime($post['published_at'])) : '',
        ];
        $this->data['admin']['authors'] = $model->authors();
        $this->data['admin']['showSavedMessage'] = $this->consumeSavedFlag();
    }

    private function consumeSavedFlag(): bool
    {
        $wasSaved = isset($_SESSION['blog_saved']);
        unset($_SESSION['blog_saved']);

        return $wasSaved;
    }

    public function action(): void
    {
        \header('Content-Type: application/json');

        $isPost = $this->isPost();
        if (!$isPost) $this->admin->jsonError('Method not allowed');

        $input = $this->admin->auth->getJsonInput();
        $action = $input['action'] ?? '';

        $this->handlePresence(action: $action, input: $input, recordType: self::RECORD_TYPE);

        $csrfValid = $this->admin->auth->validateCsrfJson($input);
        if (!$csrfValid) $this->admin->jsonError('Invalid request token. Please refresh and try again.');

        $id = (int) ($input['id'] ?? 0);

        try {
            $result = match ($action) {
                'save' => $this->save(id: $id, input: $input),
                'delete' => $this->deletePost($id, (string) ($input['redirect_target'] ?? '')),
                'restore' => $this->restorePost($id),
                'permanently_delete' => $this->permanentlyDeletePost($id),
                'upload_image' => $this->uploadImage($_FILES['image'] ?? [], (string) ($_POST['slug'] ?? '')),
                'link_targets' => ['success' => true, 'targets' => $this->linkTargets()],
                default => throw new \InvalidArgumentException('Unknown action'),
            };

            $this->admin->jsonSuccess($result);
        } catch (\Exception $e) {
            $this->admin->jsonError($e->getMessage());
        }
    }

    // =========================================================================
    // Action helpers
    // =========================================================================

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function save(int $id, array $input): array
    {
        $title = \trim((string) ($input['title'] ?? ''));
        if ($title === '') throw new \InvalidArgumentException('Title is required');

        $slug = $this->cleanSlug((string) ($input['slug'] ?? '') ?: $title);
        if ($slug === '') throw new \InvalidArgumentException('Slug is required');

        $body = BlogHtml::sanitize((string) ($input['body'] ?? '')); // The editor's DOMPurify is only a courtesy
        $isPublished = !empty($input['is_published']);
        $excerpt = \trim((string) ($input['excerpt'] ?? '')) ?: null;
        $linkText = \mb_substr(\trim((string) ($input['link_text'] ?? '')), 0, 100) ?: null;
        $authorUserId = (int) ($input['author_user_id'] ?? 0) ?: null;
        $publishedAt = $this->publishedAt(input: $input, isPublished: $isPublished);

        $pages = $this->pages();
        $model = new BlogPost($this->database());
        $existing = $id === 0 ? null : $model->getById($id);
        if ($id !== 0 && !$existing) throw new \InvalidArgumentException('Post not found');

        $heroImage = $this->ownImage((string) ($input['hero_image'] ?? ''), $existing['hero_image'] ?? null);
        $socialImage = $this->ownImage((string) ($input['social_image'] ?? ''), $existing['social_image'] ?? null);
        if ($heroImage !== null) $this->makeImageCopies($heroImage);

        $pageFields = [
            'url' => BlogSettings::indexSlug() . '/' . $slug,
            'title' => $title,
            'description' => \trim((string) ($input['description'] ?? '')),
            'robots' => $isPublished ? 'index,follow' : 'noindex,nofollow', // A draft stays out of the sitemap
            'parent_page_id' => $this->blogIndexPageId(),
        ];

        if ($id === 0) {
            $pageId = $pages->create($pageFields);
            try {
                $id = $model->create($pageId, $excerpt, $body, $heroImage, $socialImage, $authorUserId, $isPublished, $publishedAt, $linkText);
            } catch (\Throwable $e) {
                $pages->permanentDelete($pageId); // No post to show for it: free the address instead of leaving an orphan page
                throw $e;
            }
            $this->logChange(action: 'Created', id: $id, name: $title);
            $_SESSION['blog_saved'] = true;

            return ['success' => true, 'id' => $id];
        }

        $pages->update((int) $existing['page_id'], $pageFields); // Redirects the old url when the slug changed
        $model->update($id, $excerpt, $body, $heroImage, $socialImage, $authorUserId, $isPublished, $publishedAt, $linkText);
        $this->logChange(action: 'Updated', id: $id, name: $title);
        $_SESSION['blog_saved'] = true;

        return ['success' => true, 'id' => $id];
    }

    /**
     * @return array<int, array{type: string, title: string, url: string}>
     */
    private function linkTargets(): array
    {
        $trailingSlash = $this->config()->site->urlTrailingSlash ?? false;
        $targets = [];
        foreach ((new BlogPost($this->database()))->linkTargets() as $page) {
            $isHome = \in_array($page['url'], ['', '/'], true);
            $url = $isHome ? '/' : '/' . $page['url'] . ($trailingSlash ? '/' : '');
            $targets[] = [
                'type' => $page['type'],
                'title' => (string) ($page['title'] ?: $page['url']),
                'url' => $url,
            ];
        }

        return $targets;
    }

    /**
     * @param array<string, mixed> $file
     * @return array{success: bool, url: string, width: int, height: int}
     */
    private function uploadImage(array $file, string $postSlug): array
    {
        $maxUpload = \Osmium\Modules\Admin\Services\OsmiumAdmin::getMaxUploadSize();
        $stored = (new BlogImages())->store(file: $file, maxBytes: $maxUpload['bytes'], documentRoot: $_SERVER['DOCUMENT_ROOT'], postSlug: $postSlug);

        return ['success' => true] + $stored;
    }

    /**
     * What the editor's image preview loads. An image missing from the server gives '' so the editor says so, and the
     * file's modified time on the address means a stale copy in the browser is never shown for a file that has changed.
     */
    private function previewUrl(string $path): string
    {
        if ($path === '' || $path[0] !== '/') return $path;

        $file = $_SERVER['DOCUMENT_ROOT'] . $path;

        return \is_file($file) ? $path . '?v=' . \filemtime($file) : '';
    }

    /**
     * Saving a hero makes its thumbnail and its own WebP and AVIF copies when they are missing. A failure here must not
     * stop the post saving: it is logged, and the list image stays blank.
     */
    private function makeImageCopies(string $heroImage): void
    {
        $images = new BlogImages();
        foreach (['ensureThumbnail', 'ensureOptimised'] as $method) {
            try {
                $images->$method(path: $heroImage, documentRoot: $_SERVER['DOCUMENT_ROOT']);
            } catch (\Throwable $e) {
                \error_log('Blog hero ' . $method . ' failed for ' . $heroImage . ': ' . $e->getMessage());
            }
        }
    }

    /**
     * A hero or social image path is kept only when it is one this service stored, or is the path the post already has
     * (so saving an imported post doesn't clear its images)
     */
    private function ownImage(string $path, ?string $current = null): ?string
    {
        if ($path !== '' && $path === $current) return $path;

        return BlogImages::isBlogImage($path) ? $path : null;
    }

    /**
     * Soft delete: the page goes to the Pages bin and the post row stays, so a restore brings it all back.
     * An optional redirect sends the old address to another page of the site until the post is restored
     * @return array<string, mixed>
     */
    private function deletePost(int $id, string $redirectTarget): array
    {
        $this->bin()->delete($id, $redirectTarget);

        return ['success' => true];
    }

    /** @return array<string, mixed> */
    private function restorePost(int $id): array
    {
        $this->bin()->restore($id);

        return ['success' => true];
    }

    /**
     * Admins only, and only from the bin. The page goes for good too: a restored page would be an empty 404,
     * and a soft-deleted row would keep the address from being reused
     * @return array<string, mixed>
     */
    private function permanentlyDeletePost(int $id): array
    {
        $notAdmin = !$this->isAdmin();
        if ($notAdmin) throw new \RuntimeException('Permission denied');

        $model = new BlogPost($this->database());
        $post = $model->getDeletedById($id);
        if (!$post) throw new \InvalidArgumentException('Deleted post not found');

        $model->delete($id);
        $this->pages()->permanentDelete((int) $post['page_id']);
        $this->logChange(action: 'Permanently deleted', id: $id, name: (string) $post['title']);

        return ['success' => true];
    }

    /**
     * Publishing stamps the date once; a date typed into the editor wins. A published post with a future date is
     * scheduled: it goes live (page, index, sitemap) when that time arrives, with nothing else to do
     * @param array<string, mixed> $input
     */
    private function publishedAt(array $input, bool $isPublished): ?string
    {
        $typed = \trim((string) ($input['published_at'] ?? ''));
        $typedTime = $typed === '' ? false : \strtotime($typed);
        if ($typedTime !== false) return \date('Y-m-d H:i:s', $typedTime);

        return $isPublished ? \date('Y-m-d H:i:s') : null;
    }

    private function cleanSlug(string $text): string
    {
        return BlogDraft::cleanSlug($text);
    }

    private function pages(): AdminPages
    {
        return new AdminPages(
            page: $this->admin->model->page,
            urlTrailingSlash: $this->config()->site->urlTrailingSlash ?? false,
        );
    }

    private function bin(): BlogBin
    {
        return new BlogBin(new BlogPost($this->database()), $this->pages(), $this->logChange(...));
    }

    private function blogIndexPageId(): ?int
    {
        return $this->draft()->indexPageId();
    }

    private function draft(): BlogDraft
    {
        return new BlogDraft(new BlogPost($this->database()), $this->pages(), $this->logChange(...));
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function formatPost(array $post): array
    {
        $isPublished = (bool) $post['is_published'];
        $trailingSlash = $this->config()->site->urlTrailingSlash ?? false;
        $author = \trim(($post['first_name'] ?? '') . ' ' . ($post['last_name'] ?? ''));
        $date = $post['published_at'] ?? $post['updated_at'];
        $isScheduled = $isPublished && !empty($post['published_at']) && \strtotime($post['published_at']) > \time();

        return $post + [
            'url_path' => '/' . $post['url'] . ($trailingSlash ? '/' : ''),
            'edit_url' => $this->getBasePath() . 'blog/edit/?id=' . (int) $post['id'],
            'author_name' => $author,
            'hero_thumb_list' => $this->heroThumb((string) ($post['hero_image'] ?? ''), 'list'),
            'hero_thumb_grid' => $this->heroThumb((string) ($post['hero_image'] ?? ''), 'grid'),
            'status_label' => $isScheduled ? 'Scheduled' : ($isPublished ? 'Published' : 'Draft'),
            'status_class' => $isScheduled ? 'info' : ($isPublished ? 'success' : 'secondary'),
            'date_label' => $date ? \date('j M Y', \strtotime($date)) : '',
            'date_sort' => (string) $date,
        ];
    }

    /**
     * The thumbnail the lists show: core's Image picks the best of AVIF, WebP and JPG, and returns '' when there is none
     */
    private function heroThumb(string $heroImage, string $kind): string
    {
        if ($heroImage === '') return '';

        $images = (string) $this->config()->site->imagesPath;
        $base = BlogImages::thumbBase($heroImage, $kind);
        if (!\str_starts_with($base, $images . '/')) return ''; // Core's Image only looks under the images folder

        return $this->osmium->imagePath(\substr($base, \strlen($images)));
    }

    /**
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private function formatRecentPost(array $post): array
    {
        $changed = \max($post['updated_at'] ?? '', $post['deleted_at'] ?? '', $post['created_at']);

        return $this->formatPost($post) + ['updated_label' => \date('j M Y, g:ia', (\strtotime((string) $changed) ?: 0))];
    }

    private function isPost(): bool
    {
        return $_SERVER['REQUEST_METHOD'] === 'POST';
    }

    private function logChange(string $action, int $id, string $name): void
    {
        $this->admin->model->changelog->log(
            description: $action . ': ' . $name,
            recordType: self::RECORD_TYPE,
            recordId: $id,
        );
    }

    private function database(): OsmiumPDO
    {
        $database = $this->osmium->dataSource;
        $isMissing = $database === null;
        if ($isMissing) throw new \LogicException('The database is not connected');

        return $database;
    }

    private function config(): Config
    {
        $config = $this->osmium->config;
        $isMissing = $config === null;
        if ($isMissing) throw new \LogicException('The site config is not loaded');

        return $config;
    }
}
