<?php

declare(strict_types=1);

namespace Osmium\Services\Blog\Models;

use Osmium\Core\Library\ServiceLoader;
use Osmium\Core\Models\ServiceModel;

/**
 * Answers core's `page.claim` hook. Two pages are the blog's: the index (the page at /blog, or whichever section
 * BlogSettings::indexSlug() names) and a
 * published post. Everything else returns null so another service, or the page's own module folder,
 * gets its turn. The theme supplies the views; the claim only names them and hands over the data.
 *
 * An unpublished post is shown only to a signed-in admin, with $blogIsPreview true (the theme may show a banner).
 *
 * Index view <section>/views/index.phtml (blog/views/index.phtml by default) gets $blogIndex: posts (newest first) and total.
 * Each post row has hero_src, the best copy of its hero that core's Image finds, for the page to load; hero_image is the stored address.
 * Post view <section>/views/post.phtml gets $blogPost (the row), $blogAuthor and $blogPostSchema (a ready
 * <script type="application/ld+json"> tag to echo).
 */
class BlogClaim
{
    // One index page lists every post. Paging is not built yet.
    private const INDEX_LIMIT = 500;

    /**
     * @param array{pageId: int, slug: string, osmium: \Osmium\Core\Osmium, data?: array} $payload
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    public static function page(array $payload): ?array
    {
        $posts = new BlogPost($payload['osmium']->dataSource);

        $isIndex = $payload['slug'] === BlogSettings::indexSlug();
        if ($isIndex) return self::index($posts, $payload['osmium']);

        $post = $posts->findPublishedByPageId($payload['pageId']);
        $isPreview = false;

        if ($post === null && self::isAdminSession()) {
            $post = $posts->findByPageId($payload['pageId']);
            $isPreview = $post !== null;
        }

        if ($post === null) return null;

        return self::post($post, $payload, $isPreview);
    }

    /**
     * A signed-in, unlocked admin may view a draft post on the site; everyone else gets the 404.
     */
    private static function isAdminSession(): bool
    {
        if (\session_status() !== PHP_SESSION_ACTIVE) return false;

        $isSignedIn = !empty($_SESSION['admin_user_id']) && !empty($_SESSION['admin_login_time']);
        $isLocked = !empty($_SESSION['admin_locked']);

        return $isSignedIn && !$isLocked;
    }

    /**
     * @param \Osmium\Core\Osmium $osmium
     * @return array<string, mixed>
     */
    private static function index(BlogPost $posts, object $osmium): array
    {
        $all = \array_map(
            fn(array $post): array => $post + ['hero_src' => BlogImages::bestSrc((string) ($post['hero_image'] ?? ''), $osmium)],
            $posts->published(limit: self::INDEX_LIMIT),
        );

        return [
            'view' => BlogSettings::indexSlug() . '/views/index.phtml',
            'data' => ['blogIndex' => ['posts' => $all, 'total' => \count($all)]],
        ];
    }

    /**
     * Null unless the Schema service is installed to print the organisation a post can point at.
     *
     * @param \Osmium\Core\Osmium $osmium
     */
    private static function organisationId(object $osmium): ?string
    {
        $database = $osmium->dataSource;
        $noDatabase = $database === null;
        if ($noDatabase) throw new \LogicException('The database is not connected');

        $services = new ServiceLoader(new ServiceModel($database));
        if (!$services->isEnabled('schema')) return null;

        $schemaConfig = (array) ($services->serviceConfigContext()['schema'] ?? []);

        $config = $osmium->config;
        $noConfig = $config === null;
        if ($noConfig) throw new \LogicException('The site config is not loaded');

        return BlogSchema::organisationId($schemaConfig, (string) $config->site->FQDN);
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $post
     * @return array<string, mixed>
     */
    private static function post(array $post, array $payload, bool $isPreview): array
    {
        $post['hero_src'] = BlogImages::bestSrc((string) ($post['hero_image'] ?? ''), $payload['osmium']);
        $data = ['blogPost' => $post, 'blogAuthor' => BlogSchema::authorName($post), 'blogIsPreview' => $isPreview];

        // Link previews use the social image, else the hero; $site['socialImage'] is an absolute URL
        $shareImage = $post['social_image'] ?: $post['hero_image'];
        if ($shareImage) $data['site']['socialImage'] = $payload['osmium']->config->site->FQDN . $shareImage;

        $withShareImage = \array_replace_recursive($payload['data'] ?? [], $data);
        $data['blogPostSchema'] = BlogSchema::script($post, $withShareImage, self::organisationId($payload['osmium']));

        return ['view' => BlogSettings::indexSlug() . '/views/post.phtml', 'data' => $data];
    }
}
