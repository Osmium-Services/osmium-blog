<?php

declare(strict_types=1);

namespace Osmium\Services\Blog\Models;

use Osmium\Core\Library\OsmiumPDO;

/**
 * Answers core's `pages.owners` hook so the admin Pages list can mark the blog's pages "Managed by Blog",
 * link them to the blog editor and keep them from being deleted there.
 */
class BlogOwners
{
    /**
     * @param array{osmium: \Osmium\Core\Osmium} $payload
     * @return array<int, array{label: string, editUrl: string}> keyed by page id
     */
    public static function pages(array $payload): array
    {
        return self::owned(self::database($payload['osmium']));
    }

    /**
     * @param \Osmium\Core\Library\OsmiumPDO $dataSource
     * @return array<int, array{label: string, editUrl: string}> keyed by page id
     */
    private static function owned(object $dataSource): array
    {
        $posts = new BlogPost($dataSource);

        $owned = [];
        foreach ($posts->ownedPages() as $row) {
            $owned[(int) $row['page_id']] = ['label' => 'Blog post', 'editUrl' => 'blog/edit/?id=' . (int) $row['id']];
        }

        $indexPageId = $posts->indexPageId(BlogSettings::indexSlug());
        if ($indexPageId !== null) $owned[$indexPageId] = ['label' => 'Blog index', 'editUrl' => 'blog/'];

        return $owned;
    }

    /**
     * The blog's posts and index page, for the `sitemap.groups` hook: one child sitemap of its own.
     *
     * @param array{dataSource: \Osmium\Core\Library\OsmiumPDO} $payload
     * @return array{key: string, label: string, pageIds: array<int, int>, hiddenPageIds: array<int, int>}
     */
    public static function sitemapGroups(array $payload): array
    {
        return [
            'key' => 'blog',
            'label' => 'Blog',
            'pageIds' => \array_keys(self::owned($payload['dataSource'])),
            'hiddenPageIds' => (new BlogPost($payload['dataSource']))->scheduledPageIds(), // Scheduled posts join the sitemap when their time comes
        ];
    }

    /** @param \Osmium\Core\Osmium $osmium */
    private static function database(object $osmium): OsmiumPDO
    {
        $database = $osmium->dataSource;
        $isMissing = $database === null;
        if ($isMissing) throw new \LogicException('The database is not connected');

        return $database;
    }
}
