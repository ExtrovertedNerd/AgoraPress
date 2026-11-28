<?php

/**
 * Core bootstrap loads the download and installer classes.
 *
 * @package AgoraPress
 */

declare(strict_types=1);

namespace AgoraPress\Tests\ExtCatalog;

use PHPUnit\Framework\TestCase;

final class ExtWiringInstallTest extends TestCase
{
    public function testBootstrapRequiresDownloadAndInstallerClasses(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/ap-includes/bootstrap.php');
        foreach (['class-ap-ext-download.php', 'class-ap-ext-installer.php'] as $file) {
            $line = "require_once AP_ABSPATH . 'ap-includes/" . $file . "';";
            $this->assertSame(1, substr_count($src, $line), $file . ' must be required exactly once by ap-includes/bootstrap.php');
        }
    }
}
