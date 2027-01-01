<!DOCTYPE HTML PUBLIC "-//W3C//DTD HTML 4.01 Transitional//EN" "http://www.w3.org/TR/html4/loose.dtd">
<html>
<head>
<title>... Testing Telaen v2.x installation ...</title>
<meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
<style type="text/css">
h1 {
	font-family: Verdana, Geneva, sans-serif;
	font-size: 24pt;
	font-style: normal;
	line-height: normal;
	font-weight: bold;
	font-variant: normal;
	color: #3300CC;
}
.fail {
	font-family: "Courier New", Courier, monospace;
	font-size: 13pt;
	font-style: oblique;
	font-weight: bold;
	color: red;
	text-decoration: underline;
}
.codish {
	font-family: "Courier New", Courier, monospace;
	font-size: 12pt;
	color: #666666;
}
.codishsml {
	font-family: "Courier New", Courier, monospace;
	font-size: 9pt;
	color: #666666;
}
.codish2 {
	font-family: "Courier New", Courier, monospace;
	font-size: 10pt;
	color: #666666;
	white-space: pre;
}
h2 {
	font-family: Tahoma, Geneva, sans-serif;
	font-size: 16pt;
	font-style: oblique;
	font-weight: bold;
	color: #0033FF;
}
h4 {
	font-family: Tahoma, Geneva, sans-serif;
	font-size: 14pt;
	font-style: oblique;
	font-weight: bold;
	color: #0033FF;
}
h5 {
	font-family: Tahoma, Geneva, sans-serif;
	font-size: 13pt;
	color: #0033FF;
}
.pass {
	font-family: "Courier New", Courier, monospace;
	color: green;
	font-size: 13pt;
	font-weight: bold;
}
.warn {
	font-family: "Courier New", Courier, monospace;
	font-size: 13pt;
	font-style: italic;
	font-weight: bold;
	color: orange;
}
.Description {
	font-family: "Palatino Linotype", "Book Antiqua", Palatino, serif;
	font-size: 12pt;
	font-style: normal;
	font-weight: normal;
}
body,td,th {
	font-family: Verdana, Geneva, sans-serif;
	font-size: 12pt;
	color: #000000;
}
.notice {
	font-size: 10pt;
	font-style: italic;
	color: #666666;
}
.closeme {
    font-family: "Courier New", Courier, monospace;
    font-size: 10pt;
	color: #000000;
    float:right;
	font-weight: bold;
    border: 2px solid #000000;
    padding: 0px 4px 0px 4px;
}
.closeme a:link { text-decoration:none; }
.seeme a:link { font-size: 75%; text-decoration:none; }
.popup {
    left: 100px;
    top: 50px;
	font-family: "Courier New", Courier, monospace;
	font-size: 10pt;
	color: #666666;
	white-space: pre;
	position:absolute;
	border:5px solid #000000;
    padding:20px;
	display: none;
    background-color: #eeeeee;
}
</style>
    </head>
<?php
        ini_set('display_errors', 0);
        error_reporting(E_ALL);
        define('I_AM_TELAEN', 'check_install.php');
        function pout($fp, $value)
        {
            switch (gettype($value)) {
                case 'boolean':
                    fwrite($fp, ($value ? "true" : "false"));
                    break;
                case 'integer':
                case 'double':
                    fwrite($fp, $value);
                    break;
                case 'string':
                    $value = preg_replace("|'|", "\'", $value);
                    fwrite($fp, "'$value'");
                    break;
                case 'array':
                    fwrite($fp, "array(\n");
                    foreach ($value as $a => $b) {
                        fwrite($fp, "   ");
                        pout($fp, $a);
                        fwrite($fp, " => ");
                        pout($fp, $b);
                        fwrite($fp, ",\n");
                    }
                    fwrite($fp, ")");
                    break;
                default:
                    fwrite($fp, "'$value'"); break;
            }
        }
        chdir('../'); // So the include works
?>

    <h1>Intro: Talaen 2.x Installation Check</h1>
    <span class="Description">This script will test your installation and configuration of Telaen v2.x and try to give you a solution if it runs into problems.<br/>

</span>
    <h2>Checking PHP version:</h2>
<?php
        if (version_compare(PHP_VERSION, "8.2.0", "<")) {
            echo('<span class="fail">!! FAILED !!</span><br/>Talaen requires at least version 8.2; you are running ' . phpversion() . ' <br/>');
            $error = true;
        } else
            echo('<span class="pass">PASSED</span> (Running PHP version ' . phpversion() . ')');
?>
        <hr><hr><h2 class="Test">Checking for old configuration file(s)</h2>

        <span class="Description">Older versions of Telaen used 3 separate files and a different configuration method.
        Checking if the old configs are still around:</span><br/>

<?php
        $has_old_files = false;
        $old_files = array();
        foreach (array("config.languages.php", "config.php", "config.security.php") as $i) {
            if (file_exists('./inc/config/' . $i)) {
                @include "./inc/config/$i";
                $has_old_files = true;
                $old_files[] = $i;
            }
        }
        $oconfig = $GLOBALS;

        if ($has_old_files) {
            echo('<span class="warn">&lt; WARNING &gt;</span><br/>I see the following old config files:</br>');
            echo('<span class="codishsml">'); echo("\n");
            foreach ($old_files as $i) {
                echo('&nbsp;&nbsp;&nbsp;&nbsp;' . $i . '<br/>'); echo("\n");
            }
            echo('</span>'); echo("\n");
             echo('These should be deleted!<br/>');
           $warn = true;
        } else
            echo('<span class="pass">PASSED</span><br/>');
?>
        <hr><hr><h2>Checking for other old files:</h2>
        <span class="Description">With the upgrade to version 2.x, some files are no longer required and
        should be deleted. Checking for these now:</span><br/>

<?php
        $old_files = array();
        $moved_files = array();

        foreach (array('inc/lib.php', 'get_messages_list.php', 'database', 'inc/version.php') as $i) {
            if (file_exists('./' . $i)) {
                $old_files[] = $i;
            }
        }

        if (count($old_files) > 0) {
            echo('<span class="warn">&lt; WARNING &gt;</span><br/>I see the following old files/dirs:<br/>');
            echo('<span class="codishsml">'); echo("\n");
            foreach ($old_files as $i) {
                echo('&nbsp;&nbsp;&nbsp;&nbsp;' . $i . '<br/>');
            }
            echo('</span>'); echo("\n");
            echo('These should be deleted!<br/>');
            $warn = true;
        } else
            echo('<span class="pass">PASSED</span><br/>');
?>

        <hr><hr><h2>Checking for other old files:</h2>
        <span class="Description">With the upgrade to version 2.x, some files have been moved from
            their old locations. Checking for these now:</span><br/>
<?php
        foreach (array('langs', 'editors', 'themes') as $i) {
            if (file_exists('./' . $i)) {
                $has_old_files = true;
                $moved_files[] = $i;
            }
        }

        if (count($moved_files) > 0) {
            echo('<span class="warn">&lt; WARNING &gt;</span><br/>I see the following moved files/dirs:<br/>');
            echo('<span class="codishsml">'); echo("\n");
            foreach ($moved_files as $i) {
                echo('&nbsp;&nbsp;&nbsp;&nbsp;' . $i . '<br/>');
            }
            echo('</span>'); echo("\n");
            echo('You should move your local changes to <span class="codish">./inc</span>!');
            $warn = true;
        }

        $stale_files = array_filter(array('inc/config', 'inc/langs', 'inc/news', 'inc/init.php'), 'file_exists');

        if ($stale_files) {
            echo('<span class="warn">&lt; WARNING &gt;</span><br/>Telaen no longer reads these, but they are still in your public space:<br/>');
            echo('<span class="codishsml">'.implode('<br/>', $stale_files).'</span><br/>');
            echo('Move your own files to <span class="codish">../include</span>, then delete these.<br/>');
            $warn = true;
        }
?>
        <hr><hr><h2>Testing include/config/configv2.php</h2>
        <span class="notice">(if the script stops here, there are parsing problems with your file; try getting a fresh copy and re-editing it)</span><br/>

        <span class="Description">Telaen configuration is located in the </span><span class="codish">include/config folder</span><span class="Description"> in </span><span class="codish">configv2-default.php</span><span class="Description"> and
        </span><span class="codish">configv2.php</span><span class="Description">. Checking now:</span><br/>

<?php
$config = array();
@include '../include/config/configv2.php';
if (count($config) == 0) {
    $nconfig = array();
    echo('<span class="fail">!! FAILED !!</span><br/>I don\'t see, or cannot read, your <span class="codish">configv2.php</span> file.');
    //
    // Try to create one for them...
    //
    $keep = array('appname', 'themes', 'languages', 'default_theme',
        'default_language', 'log_errors', 'log_fname');
    // $config = array();
    @include '../include/config/configv2-default.php';
    if (count($config) > 0) {
        foreach ($config as $key => $value) {
            if (!in_array($key, $keep) && ($value != ${$key})) {
                $nconfig[$key] = ${$key};
            }
        }
        $nconfig['capa_override']['PIPELINING'] = $mail_use_pipelining;
        $nconfig['capa_override']['ATOP'] = $mail_use_atop;
        $nconfig['capa_override']['UIDL'] = $mail_use_uidl;
        $nconfig['capa_override']['APOP'] = $mail_use_apop;
        $fp = @fopen('/tmp/configv2.php.new', 'w');
        if ($fp) {
            fwrite($fp, "<?php\n");
            fwrite($fp, "/*\n");
            fwrite($fp, " * Auto-created Telaen config file:::\n");
            fwrite($fp, " *    written:".date("D M j G:i:s T Y")."\n");
            fwrite($fp, " *    DO NOT USE WITHOUT DOUBLE AND TRIPLE CHECKING!!\n");
            fwrite($fp, " */\n\n");
            fwrite($fp, "defined('I_AM_TELAEN') or die('Direct access not permitted');\n");
            if (!empty($appname)) {
                fwrite($fp, "\$config['appname'] = '$appname';\n");
            } else {
                fwrite($fp, "/* \$config['appname'] = '<whatever>'; */\n");
            }
            fwrite($fp, "@include('../include/news/news.system.php');\n");
            fwrite($fp, "\$config['systemNews'] = \$systemNews;\n");
            fwrite($fp, "/*\n");
            fwrite($fp, " * Local diffs from configv2-default.php\n");
            fwrite($fp, " * Based on old Telaen 1.x config.* files\n");
            fwrite($fp, " */\n");
            foreach ($nconfig as $key => $value) {
                fwrite($fp, "\$config['$key'] = ");
                if ($value == "") $value = "";
                if ($key == 'dirperm' ||$key == 'default_umask') {
                    $value = '0'.decoct($value);
                }
                if (preg_match('|timezone|', $key)) $value = "$value";
                // pout($fp, $value);
                fwrite($fp, var_export($value, true));
                fwrite($fp, ";\n");
            }
            fclose($fp);
            echo('I tried to draft one based on your old configs. It can be found at:&nbsp;');
            echo('<span class="codish">/tmp/configv2.php.new</span>&nbsp;&nbsp;');
            echo('<span class="seeme"><a href="javascript:void(0)" onclick="document.getElementById(\'pop\').style.display=\'block\'">');
            echo('&lt;see it&gt;</a></span>');
            echo('<br/><div id="pop" class="popup">'); echo("\n");
            echo('<div class="closeme">');
            echo('<a href="javascript:void(0)" onclick="document.getElementById(\'pop\').style.display=\'none\'">X</a>');
            echo('</div><br/>');
            echo("\n<br/>\n");
            $show =  file('/tmp/configv2.php.new');
            foreach ($show as $line) {
                echo htmlspecialchars($line);
            }
            echo("</div>\n");
        }
    } else {
        echo ('You must create one based on your old configs (or from scratch).');
    }
    $error = true;
} else {
    echo('<span class="pass">PASSED</span> <br/>');
    $temporary_directory = $config['temporary_directory'];
    echo("<hr><h4>- Testing your \$config['temporary_directory'] variable: $temporary_directory... </h4>");

    // Now start checking the location and perms for $temporary_directory
    // Location vars
    $localpath = realpath('./');
    $temppath = realpath($temporary_directory);

    // For webserver uid/gid info
    $uidisvalid = 0;
    $tmpfname = tempnam("/tmp", "TELAEN-");
    $fd = @fopen($tmpfname, "w");
    if ($fd) {
        if (fwrite($fd, "foo")) {
            fclose($fd);
            // we know the file was created
            $uid = fileowner($tmpfname);
            $gid = filegroup($tmpfname);
            unlink($tmpfname);
            $uidisvalid = 1;
        }
    }

    echo('<h5>-- Can we write it?...</h5>');
    if (!is_writable($temporary_directory)) {
        echo('<span class="fail">!! FAILED !!</span>
		<br/>The path given in <span class="codish">$temporary_directory</span> points to a folder that is not writable<br/>
		The user wich your webserver runs on (apache in *nix or IUSR_name in windows) MUST have rights to create folder and files<br/>
		on this directory. Try <span class="codish">chmod</span> or Properties dialog<br/>');
        echo("The directory should be mode 700");
        if ($uidisvalid) {
            echo(" with a Owner of $uid and Group of $gid");
        }
        echo(".<br/>");
        $error = true;
    } else {
        // We know it's writable, but how secure is it?
        // Note: If $uidisvalid is 0, then we were not able to
        //       get the web server uid/gid, most likely due to
        //       an open_basedir issue. Since we know $temporary_directory
        //       is writable now, get that info here :)
        if (!$uidisvalid) {
            $tmpfname = tempnam("$temporary_directory", "TELAEN-");
            $fd = @fopen($tmpfname, "w");
            if ($fd) {
                if (fwrite($fd, "foo")) {
                    fclose($fd);
                    // we know the file was created
                    $uid = fileowner($tmpfname);
                    $gid = filegroup($tmpfname);
                    unlink($tmpfname);
                    $uidisvalid = 1;
                }
            }
        }
        $tuid = fileowner($temporary_directory);
        $tgid = filegroup($temporary_directory);
        $mode = substr(sprintf('%o', fileperms($temporary_directory)), -3);

        echo('<span class="pass">PASSED</span>');
        echo("<h5>-- check the permissions..</h5></br>The directory should be mode 700");
        if ($uidisvalid) {
            echo(" with a Owner of $uid and Group of $gid");
        }
        echo(". Let's see how close you are:<br/>");
        echo("Your mode is $mode, Owner is $tuid and Group is $tgid...   ");
        if ($mode != "700" ||
            ($uidisvalid && (($tuid != $uid) || ($tgid != $gid)))) {
            echo('<span class="warn">&lt; WARNING &gt;</span><br/>Not setup securely!');
            $warn = true;
        } else {
            echo('<br/><span class="pass">PASSED</span>');
        }
    }

    echo('<h5>-- Is it a safe location?...</h5>');
    if (substr($temppath, 0, strlen($localpath)) == $localpath) {
        echo('<span class="warn">&lt; WARNING &gt;</span>
		<br/>The path given in $temporary_directory points to a folder inside the main folder<br/>
		Eg. main folder is /var/html/telaen and temp folder is /var/html/telaen/tmp<br/>
		There are security issues using this configuration, please choose a non-shared folder to store temporary files<br/>
		/var/telaen is a good choice');
        $warn = true;
    } else {
        echo('<span class="pass">PASSED</span>');
    }

    echo("<hr><hr><h2>- Testing your Composer packages...</h2>");

    // The libraries are installed by Composer in ../vendor, beside the web root.
    $autoload = realpath(__DIR__.'/../../vendor/autoload.php');
    echo("<hr><h4>- Looking for vendor/autoload.php...</h4>");
    if (!$autoload) {
        echo('<span class="fail">!! FAILED !!</span>
		<br/>Cannot find vendor/autoload.php. Run <span class="codish">composer install --no-dev</span> in the folder above this one.');
        $error = true;
    } else {
        echo('<span class="pass">PASSED</span>');
        require_once $autoload;
        echo("<hr><h4>-- Now checking that the libraries load... </h4>");
        $missing = [];
        foreach (['Smarty\\Smarty', 'PHPMailer\\PHPMailer\\PHPMailer', 'Html2Text\\Html2Text', 'Telaen\\Telaen'] as $class) {
            if (!class_exists($class)) {
                $missing[] = $class;
            }
        }
        if (!function_exists('htmLawed')) {
            $missing[] = 'htmLawed()';
        }
        if ($missing) {
            echo('<span class="fail">!! FAILED !!</span><br/>Not found: '.htmlspecialchars(implode(', ', $missing)));
            $error = true;
        } else {
            echo('<span class="pass">PASSED</span>');
        }
    }

    echo("<hr><h4>-- Now checking that vendor/ is not inside your public space... </h4>");
    if (is_readable('./vendor/') || is_readable('./smarty/') || is_readable('./smarty_move_me/')) {
        echo('<span class="warn">&lt; WARNING &gt;</span>
		<br/>There is a library folder (vendor, smarty or smarty_move_me) here in your public space. It should be removed!');
        $warn = true;
    } else {
        echo('<span class="pass">PASSED</span>');
    }
}

$megs16 = 16 * 1024 * 1024;
$megs32 = $megs16 * 2;

$iniLimit = ini_get('memory_limit');
$tempSize = str_replace('K', '*1024', str_replace('M', '*1024*1024', str_replace('G', '*1024*1024*1024', $iniLimit)));

if ($tempSize) {
    eval("\$memoryLimit = $tempSize;");
} else {
    $iniLimit = "Unlimited";
}
echo("<hr><hr><h2>Testing your PHP configuration</h2>");

echo("<hr><h4>Testing your memory limits</h4>");

if ($tempSize && $memoryLimit < $megs16) {
    echo('<span class="fail">!! FAILED !!</span>
	<br/>PHP.ini\'s memory_limit</font> must be at least <code>16M</code> (We recommend 32M (32 MegaBytes)');
    $error = true;
} elseif ($tempSize && $memoryLimit >= $megs16 && $memoryLimit < $megs32) {
    echo('<span class="warn">&lt; WARNING &gt;</span>
	<br/>PHP.ini\'s memory_limit</font> should be at least 32 (32 MegaBytes), but may still work.');
    $warn = true;
} else {
    echo('<span class="pass">PASSED</span>  (memory_limit: '.$iniLimit.')');
}

echo('<hr><h4>Testing for safe_mode</h4>');

if (ini_get('safe_mode')) {
    echo('<span class="warn">&lt; WARNING &gt;</span>
	<br/>PHP.ini\'s safe_mode is on. You may have problems with this configuration');
    $warn = true;
} else {
    echo('<span class="pass">PASSED</span>');
}

echo('<hr><h4>Testing for SQLITE3</h4>');

$tfile = '/tmp/telaen-'.uniqid().'-test.db';
$foo = new SQLite3($tfile);
if ($foo) {
    echo('<span class="pass">PASSED</span>');
    unlink($tfile);
} else {
    echo('<span class="fail">!! FAILED !!</span>');
	echo("<br/>Could not create a SQLite3 instance at: $tfile");
    $error = true;
}

echo('<hr><h4>Testing for mb_*() support</h4>');

if (function_exists('mb_convert_encoding') && function_exists('mb_internal_encoding')) {
    echo('<span class="pass">PASSED</span>');
} else {
    echo('<span class="fail">!! FAILED !!</span>');
	echo("<br/>mb_*() support missing");
    $error = true;
}

echo('<hr><h4>Testing for STARTTLS support</h4>');

if (function_exists('stream_socket_enable_crypto')) {
    echo('<span class="pass">PASSED</span>');
} else {
    echo('<span class="fail">!! FAILED !!</span>');
	echo("<br/>stream_socket_enable_crypto() not available for STARTTLS");
    $error = true;
}

echo('<hr><h4>Testing for hash() support</h4>');

if (function_exists('hash') && ($foo = hash('md5', "test"))) {
    echo('<span class="pass">PASSED</span>');
} else {
    echo('<span class="fail">!! FAILED !!</span>');
	echo("<br/>hash('md5', ) not available");
    $error = true;
}

echo('<hr><h4>Testing for file upload support</h4>');

if (ini_get('file_uploads')) {
    echo('<span class="pass">PASSED</span>');
} else {
    echo('<span class="fail">!! FAILED !!</span>');
	echo("<br/>file uploads not available. Will not be able to send Email attachments.");
    $error = true;
}

echo('<br/><hr><hr><hr><br/>');
if ($error) {
?>

                Your system is not ready to run Telaen.<br>
                <h3>Please fix all <span class="fail">!! FAILED !!</span> topics and run this page again</h3>
<?php
        } else {
?>
                Your system appears to be ready to run Telaen.<br><br>
<?php
    if ($warn) {
?>
                    There are some <span class="warn">&lt; WARNINGS &gt;</span> that should be fixed before you deploy your webmail.<br/>
                    <br/>
<?php
    }
?>

                Before you start using, make sure you've correctly configured your <span class="codish">$smtp_server</span><br/>
                variable. If you will be using an external SMTP server, check to see if you need SMTP Authentication or not;
                if you do, but don't configure it correctly,  users will<br/>
                receive a "unauthorized relay" error message while sending mails.<br/><br/><br/>
                <h3>To start using your webmail, please delete or rename the
                <span class="codish">extra/check_install.php</span> file AND <a href="../">CLICK HERE TO CONTINUE</a></h3>
<?php
}
?>
    </body>
</html>
