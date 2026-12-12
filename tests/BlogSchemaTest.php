<?php

declare(strict_types=1);

namespace Tests\Services\Blog;

use Osmium\Services\Blog\Models\BlogSchema;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../models/BlogSchema.php';

/**
 * A post's publisher: the Schema service's organisation by its id when there is one, otherwise the post's own.
 */
final class BlogSchemaTest extends TestCase
{
    private const SITE = ['FQDN' => 'https://example.test', 'name' => 'Example', 'logoDark' => '/logo.png'];

    public function test_without_the_schema_service_the_post_names_its_own_publisher(): void
    {
        $publisher = $this->publisher(null);

        $this->assertSame(
            ['@type' => 'Organization', 'name' => 'Example', 'logo' => ['@type' => 'ImageObject', 'url' => 'https://example.test/logo.png']],
            $publisher,
        );
    }

    public function test_with_the_schema_service_the_publisher_is_a_reference(): void
    {
        $publisher = $this->publisher('https://example.test/#organization');

        $this->assertSame(['@id' => 'https://example.test/#organization'], $publisher);
    }

    public function test_the_id_uses_the_address_saved_in_schema(): void
    {
        $id = BlogSchema::organisationId(['url' => ' https://www.example.test/ '], 'https://example.test');

        $this->assertSame('https://www.example.test/#organization', $id);
    }

    public function test_the_id_falls_back_to_the_site_address(): void
    {
        $id = BlogSchema::organisationId(['url' => ''], 'https://example.test/');

        $this->assertSame('https://example.test/#organization', $id);
    }

    /** @return array<string, mixed> */
    private function publisher(?string $organisationId): array
    {
        $html = BlogSchema::script([], ['site' => self::SITE], $organisationId);

        return \json_decode(\strip_tags($html), true)['publisher'];
    }
}
