<?php

/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/

namespace Telaen;

/**
 * What a site still lacks before it can run.
 * Uses nothing of Composer or of a web request, so that a script can load it.
 */
final class SetupCheck
{
    public const EXTENSIONS = ['mbstring', 'openssl', 'sqlite3'];

    /**
     * What can be told before the settings are read
     * @param string $include The include folder
     * @param string $vendor Composer's vendor folder
     * @param string[] $extensions PHP extensions Telaen cannot do without
     * @return string[] One line for each problem
     */
    public static function installation(string $include, string $vendor, array $extensions = self::EXTENSIONS): array
    {
        $problems = [];
        if (!@is_file("$vendor/autoload.php")) {
            $problems[] = "$vendor/autoload.php is missing; run 'composer install --no-dev'";
        }
        foreach ($extensions as $extension) {
            if (!extension_loaded($extension)) {
                $problems[] = "the PHP extension $extension is not loaded";
            }
        }
        // open_basedir makes these warn, and a warning can show the path in the page
        if (!@is_file("$include/config/configv2.php") || !@is_readable("$include/config/configv2.php")) {
            $problems[] = "$include/config/configv2.php is missing or PHP cannot read it";
        }
        return $problems;
    }

    /**
     * What is wrong with the settings
     * @param array $config The settings as Telaen_core::loadConfig() gives them
     * @param string $include The include folder
     * @param string $web The web root, where a relative data folder starts
     * @param \Closure|null $writable Whether PHP can write in a folder, if the caller does not run as PHP
     * @return string[] One line for each problem
     */
    public static function settings(array $config, string $include, string $web, ?\Closure $writable = null): array
    {
        // the second test is for a folder that may be written but not entered
        $writable ??= fn (string $folder) => @is_writable($folder) && @file_exists("$folder/.");
        $problems = [];
        $data = $config['temporary_directory'] ?? null;
        if (!is_string($data) || $data === '' || str_contains($data, 'ChangeMe')) {
            $problems[] = "set temporary_directory in $include/config/configv2.php";
        } else {
            $path = preg_match('~^([/\\\\]|[a-z]:)~i', $data) ? $data : "$web/$data";
            // not added for the owner: the site would then lose sight of the user folders it has
            if (!str_ends_with($data, '/') && !str_ends_with($data, DIRECTORY_SEPARATOR)) {
                $problems[] = "add a / to the end of temporary_directory $data, then move the user folders into it: "
                    ."they are beside it now, with names that begin '".basename($data)."'";
            }
            if (!@is_dir($path)) {
                $problems[] = "temporary_directory $data does not exist";
            } elseif (!$writable($path)) {
                $problems[] = "PHP cannot write to temporary_directory $data";
            }
        }
        // user_tl.php shows 'default' when the chosen theme has no templates
        $theme = $config['default_theme'] ?? null;
        $chosen = is_string($theme) && @is_file("$include/themes/$theme/login.tpl");
        if (!$chosen && !@is_file("$include/themes/default/login.tpl")) {
            $problems[] = 'no templates for default_theme '.var_export($theme, true)." or for 'default' in $include/themes/";
        }
        return $problems;
    }

    /**
     * End the request if there is a problem. The page says nothing about the server.
     * @param string[] $problems
     */
    public static function refuse(array $problems): void
    {
        if (!$problems) {
            return;
        }
        foreach ($problems as $problem) {
            error_log("Telaen cannot run: $problem");
        }
        http_response_code(503);
        header('Content-Type: text/plain; charset=UTF-8');
        header('Cache-Control: no-store');
        echo "Telaen is not ready. The PHP error log says why.\n";
        exit;
    }
}
