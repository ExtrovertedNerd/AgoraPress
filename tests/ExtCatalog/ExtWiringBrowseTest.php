<?php

/**
 * Core bootstrap loads the catalog and browse classes.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use PHPUnit\Framework\TestCase;

final class ExtWiringBrowseTest extends TestCase
{
    public function testBootstrapRequiresCatalogAndBrowseClasses(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/ap-includes/bootstrap.php');
        foreach (['class-ap-minisign.php', 'class-ap-ext-http.php', 'class-ap-ext-catalog.php', 'class-ap-ext-catalog-store.php', 'class-ap-ext-browse.php'] as $file) {
            $line = "require_once AP_ABSPATH . 'ap-includes/" . $file . "';";
            $this->assertSame(1, substr_count($src, $line), $file . ' must be required exactly once by ap-includes/bootstrap.php');
        }
    }
}
