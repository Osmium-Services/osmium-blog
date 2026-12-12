<?php

declare(strict_types=1);

namespace Osmium\Services\Blog\Models;

use Osmium\Core\Library\OsmiumPDO;
use Osmium\Core\Models\Model;

class BlogPost extends Model
{
    protected ?string $sqlDir = __DIR__ . '/sql';

    public function __construct(OsmiumPDO $database)
    {
        parent::__construct(database: $database, tableName: 'blog_posts');
    }

    /**
     * The published post behind a pages row, or null when the page is not a post (or is still a draft)
     * @return array<string, mixed>|null
     */
    public function findPublishedByPageId(int $pageId): ?array
    {
        $sql = $this->loadSqlFile('blog-post-get-published-by-page.sql');
        $this->database->query($sql);
        $this->database->bind(param: ':page_id', value: $pageId);
        $this->bindNow();
        $post = $this->database->single();

        return $post === false ? null : $post;
    }

    /** The moment "live" is judged against: PHP's clock, the same one that stamps published_at */
    private function bindNow(): void
    {
        $this->database->bind(param: ':now', value: \date('Y-m-d H:i:s'));
    }

    /**
     * Page ids of posts that are published but dated in the future: a scheduled post is not live, so the sitemap leaves it out
     *
     * @return array<int, int>
     */
    public function scheduledPageIds(): array
    {
        $this->database->query($this->loadSqlFile('blog-post-list-scheduled.sql'));
        $this->bindNow();

        return \array_map('intval', \array_column($this->database->resultset(), 'page_id'));
    }

    /**
     * The post behind a pages row whatever its state (draft or published), for an admin's preview
     * @return array<string, mixed>|null
     */
    public function findByPageId(int $pageId): ?array
    {
        $this->database->query($this->loadSqlFile('blog-post-get-by-page.sql'));
        $this->database->bind(param: ':page_id', value: $pageId);
        $post = $this->database->single();

        return $post === false ? null : $post;
    }

    /**
     * Every post with its page's url and title and its author's name, newest first
     * @return list<array<string, mixed>>
     */
    public function listAll(): array
    {
        $this->database->query($this->loadSqlFile('blog-post-list.sql'));

        return $this->database->resultset();
    }

    /**
     * Posts created or changed in the last 24 hours, newest change first, capped at 10
     * @return list<array<string, mixed>>
     */
    public function listRecent(): array
    {
        $this->database->query($this->loadSqlFile('blog-post-list-recent.sql'));

        return $this->database->resultset();
    }

    /**
     * Every post whose page is in the bin, with its page's url and title, most recently deleted first
     * @return list<array<string, mixed>>
     */
    public function listDeleted(): array
    {
        $this->database->query($this->loadSqlFile('blog-post-list-deleted.sql'));

        return $this->database->resultset();
    }

    /**
     * A post whose page is in the bin, or null when the post is not there or is not deleted
     * @return array<string, mixed>|null
     */
    public function getDeletedById(int $id): ?array
    {
        $this->database->query($this->loadSqlFile('blog-post-get-deleted.sql'));
        $this->database->bind(param: ':id', value: $id);
        $post = $this->database->single();

        return $post === false ? null : $post;
    }

    /** @return array<string, mixed>|null */
    public function getById(int $id): ?array
    {
        $this->database->query($this->loadSqlFile('blog-post-get.sql'));
        $this->database->bind(param: ':id', value: $id);
        $post = $this->database->single();

        return $post === false ? null : $post;
    }

    /**
     * Active admin users who can be named as an author
     * @return list<array<string, mixed>>
     */
    public function authors(): array
    {
        $this->database->query($this->loadSqlFile('blog-authors.sql'));

        return $this->database->resultset();
    }

    public function create(int $pageId, ?string $excerpt, string $body, ?string $heroImage, ?string $socialImage, ?int $authorUserId, bool $isPublished, ?string $publishedAt, ?string $linkText = null): int
    {
        $this->database->query($this->loadSqlFile('blog-post-insert.sql'));
        $this->database->bind(param: ':page_id', value: $pageId);
        $this->bindContent($excerpt, $body, $heroImage, $socialImage, $authorUserId, $isPublished, $publishedAt, $linkText);
        $this->database->execute();

        return (int) $this->database->lastInsertId();
    }

    public function update(int $id, ?string $excerpt, string $body, ?string $heroImage, ?string $socialImage, ?int $authorUserId, bool $isPublished, ?string $publishedAt, ?string $linkText = null): void
    {
        $this->database->query($this->loadSqlFile('blog-post-update.sql'));
        $this->database->bind(param: ':id', value: $id);
        $this->bindContent($excerpt, $body, $heroImage, $socialImage, $authorUserId, $isPublished, $publishedAt, $linkText);
        $this->database->execute();
    }

    /** Marks the post as just changed, for bin and restore, which only touch its page. */
    public function touch(int $id): void
    {
        $this->database->query($this->loadSqlFile('blog-post-touch.sql'));
        $this->database->bind(param: ':id', value: $id);
        $this->database->execute();
    }

    public function delete(int $id): void
    {
        $this->database->query($this->loadSqlFile('blog-post-delete.sql'));
        $this->database->bind(param: ':id', value: $id);
        $this->database->execute();
    }

    private function bindContent(?string $excerpt, string $body, ?string $heroImage, ?string $socialImage, ?int $authorUserId, bool $isPublished, ?string $publishedAt, ?string $linkText = null): void
    {
        $this->database->bind(param: ':excerpt', value: $excerpt);
        $this->database->bind(param: ':link_text', value: $linkText);
        $this->database->bind(param: ':body', value: $body);
        $this->database->bind(param: ':hero_image', value: $heroImage);
        $this->database->bind(param: ':social_image', value: $socialImage);
        $this->database->bind(param: ':author_user_id', value: $authorUserId);
        $this->database->bind(param: ':is_published', value: $isPublished ? 1 : 0);
        $this->database->bind(param: ':published_at', value: $publishedAt);
    }

    /**
     * Pages the editor can link to: ordinary pages, shop categories and products, and published
     * posts (never drafts). Each row is id, url, title and type (page|category|product|post).
     * @return list<array<string, mixed>>
     */
    public function linkTargets(): array
    {
        $this->database->query($this->loadSqlFile('blog-link-targets.sql'));
        $this->bindNow();

        return $this->database->resultset();
    }

    /**
     * Published posts, newest first, for the blog index and a theme's "latest posts". Each row has
     * id, excerpt, link_text (the wording for the post's link, or null), hero_image, published_at, url (the page address without a leading slash - link
     * with $urls->to('/' . $url . '/')), title and the author's first_name and last_name. Posts dated
     * in the future (scheduled) stay hidden until their time.
     * @return list<array<string, mixed>>
     */
    public function published(int $limit, int $offset = 0): array
    {
        $this->database->query($this->loadSqlFile('blog-post-list-published.sql'));
        $this->database->bind(param: ':limit', value: $limit, type: \PDO::PARAM_INT);
        $this->database->bind(param: ':offset', value: $offset, type: \PDO::PARAM_INT);
        $this->bindNow();

        return $this->database->resultset();
    }

    /** @return list<array<string, mixed>> */
    public function latest(int $count): array
    {
        return $this->published(limit: $count);
    }

    public function countPublished(): int
    {
        $this->database->query($this->loadSqlFile('blog-post-count-published.sql'));
        $this->bindNow();

        return (int) ($this->database->single()['total'] ?? 0);
    }

    /**
     * Every pages row a post sits behind (binned pages too, so the Pages bin cannot permanently delete one), as post id and page id, for the admin Pages list
     * @return list<array<string, mixed>>
     */
    public function ownedPages(): array
    {
        $this->database->query($this->loadSqlFile('blog-owned-pages.sql'));

        return $this->database->resultset();
    }

    public function indexPageId(string $url): ?int
    {
        $this->database->query($this->loadSqlFile('blog-index-page.sql'));
        $this->database->bind(param: ':url', value: $url);
        $row = $this->database->single();

        return $row === false ? null : (int) $row['id'];
    }
}
