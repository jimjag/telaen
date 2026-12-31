<?php

namespace Telaen\Tests;

trait TempDir
{
    private static function makeTempDir(string $tag): string
    {
        $dir = sys_get_temp_dir().'/tln_'.$tag.'_'.bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);

        return $dir;
    }

    private static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $f) {
            $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}
