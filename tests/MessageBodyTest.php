<?php

namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Telaen\Telaen;
use Telaen\Telaen_core;

class MessageBodyTest extends TestCase
{
    use TempDir;

    private string $dir;
    private Telaen $tln;

    protected function setUp(): void
    {
        $this->dir = self::makeTempDir('body').'/';
        $this->tln = new Telaen();
        $this->tln->userfolder = $this->dir;
        $this->tln->config['allow_html'] = true;
        $this->tln->config['log_debug'] = false;
        $this->tln->sanitize = true;
        $this->tln->initTdb();
        mkdir($this->dir.'inbox');
        mkdir($this->dir.'_tmp');
    }

    protected function tearDown(): void
    {
        $this->tln->tdb->syncMessages();
        self::removeTree(rtrim($this->dir, '/'));
    }

    /** Store a message the way a mail fetch leaves it, then parse it */
    private function parsed(string $file): array
    {
        $uidl = md5($file);
        copy($file, $this->dir.'inbox/'.$uidl.'.eml');
        $msg = ['uidl' => $uidl, 'folder' => 'inbox', 'localname' => $uidl.'.eml', 'flat' => true,
            'bparsed' => false, 'type' => 'text', 'subtype' => 'plain', 'size' => 1, 'headers' => []];
        $this->tln->tdb->newMessage($msg);
        $msg = $this->tln->tdb->getMessage($uidl, 'inbox');
        $this->assertTrue($this->tln->parseBody($msg));

        return $msg;
    }

    private static function hostile(string $name): string
    {
        return __DIR__.'/fixtures/hostile/'.$name;
    }

    public function testMultipartHtmlIsSanitized(): void
    {
        $msg = $this->parsed(self::hostile('01-multipart-html.eml'));
        $this->assertSame(['text', 'html'], [$msg['type'], $msg['subtype']]);
        $html = $this->tln->renderBody($msg);
        $this->assertStringContainsString('<b>there</b>', $html);
        foreach (['<script', 'onclick', 'css-text', 'Ttl'] as $bad) {
            $this->assertStringNotContainsString($bad, $html);
        }
        $this->assertStringNotContainsString('href="javascript:', $html);
    }

    public function testPlainPartOfMultipartIsEscaped(): void
    {
        $msg = $this->parsed(self::hostile('02-mixed-plain.eml'));
        $this->assertSame(['text', 'plain'], [$msg['type'], $msg['subtype']]);
        $html = $this->tln->renderBody($msg);
        $this->assertStringContainsString('&lt;script&gt;XSSBODY()', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('<script>XSSBODY()</script>', $this->tln->bodyText($msg));
    }

    public function testUnknownTypeIsShownAsText(): void
    {
        $html = $this->tln->renderBody($this->parsed(self::hostile('03-text-xml.eml')));
        $this->assertStringContainsString('&lt;script&gt;', $html);
        $this->assertStringNotContainsString('<script', $html);
    }

    public function testBodyCachedByAnOlderVersionIsSanitizedWhenShown(): void
    {
        $msg = $this->parsed(self::hostile('01-multipart-html.eml'));
        file_put_contents($this->dir.'inbox/'.$msg['localname'].'.msg', '<b>old</b><script>XSSBODY()</script>');
        $msg['type'] = 'multipart';
        $msg['subtype'] = 'alternative';
        $html = $this->tln->renderBody($msg);
        $this->assertStringContainsString('<b>old</b>', $html);
        $this->assertStringNotContainsString('<script', $html);
    }

    public function testInlineImagesPointAtTheAttachment(): void
    {
        $msg = $this->parsed(self::hostile('04-related-cid.eml'));
        $html = $this->tln->renderBody($msg);
        $this->assertStringNotContainsString('cid:', $html);
        $this->assertSame(2, preg_match_all('/src="(download\.php\?[^"]+)"/', $html, $m));
        $names = array_column($this->tln->tdb->getAttachments($msg), 'name');
        $this->assertCount(2, array_unique($names));
        foreach ($m[1] as $i => $url) {
            parse_str(parse_url(html_entity_decode($url), PHP_URL_QUERY), $q);
            $this->assertSame([$msg['uidl'], 'inbox'], [$q['uidl'], $q['folder']]);
            $this->assertContains($q['name'], $names);
        }
    }

    public function testAllowHtmlOffShowsText(): void
    {
        $this->tln->config['allow_html'] = false;
        $html = $this->tln->renderBody($this->parsed(self::hostile('01-multipart-html.eml')));
        $this->assertStringContainsString('Hello', $html);
        $this->assertStringNotContainsString('<b>', $html);
    }

    public function testAdminCanStillTurnSanitizingOff(): void
    {
        $this->tln->sanitize = false;
        $html = $this->tln->renderBody($this->parsed(self::hostile('01-multipart-html.eml')));
        $this->assertStringContainsString('<script>', $html);
    }

    public static function hostileHtml(): array
    {
        return array_map(fn ($h) => [$h], [
            '<p onclick=x()>a</p>', '<img src=x onerror=x()>', '<svg onload=x()></svg>',
            '<svg><script>x()</script></svg>', '<base href="http://evil/">',
            '<meta http-equiv=refresh content="0;url=http://evil">', '<link rel=stylesheet href=http://evil/x.css>',
            '<style>p{}</style>', '<STYLE type=x>p{}</STYLE >', '<title><script>x()</script></title>',
            '<scr<script></script>ipt>x()</script>', '<style><img src=x onerror=x()>', '<iframe src=x></iframe>',
            '<form action=http://evil><input name=p></form>', '<div style="position:fixed">d</div>',
        ]);
    }

    #[DataProvider('hostileHtml')]
    public function testSanitizerDropsActiveContent(string $in): void
    {
        $out = Telaen_core::sanitizeHTML($in);
        $this->assertDoesNotMatchRegularExpression(
            '/<\s*(script|style|link|meta|base|iframe|form|input|svg|title)\b|<[^>]+\s(on\w+|style)\s*=/i',
            $out
        );
    }

    /** In the frame of the read page, a link that stays would replace the message, or with _top the whole page */
    public static function linksThatLeave(): array
    {
        $a = '<a href="https://example.org/"';

        return array_map(fn ($h) => [$h], [
            "$a>x</a>", "$a target=\"_self\">x</a>", "$a target=\"_top\">x</a>", "$a TARGET=_parent REL=opener>x</a>",
            "$a target=\"msgbody\" rel=\"nofollow\">x</a>", "<A HREF=\"https://example.org/\"\ntarget=\"_top\">x</A>",
            '<a href="mailto:a@b.c">x</a>',
            // an address that only looks like a jump within the mail
            '<a href="">x</a>', '<a href>x</a>', '<a href="x#y">x</a>', '<a href="?a#y">x</a>', '<a href="/#y">x</a>',
            '<a href="//example.org/#y">x</a>', '<a href="https://example.org/#y">x</a>', '<a href="javascript:#y">x</a>',
            '<a href="&nbsp;#y">x</a>', '<a href="&amp;#35;y">x</a>', "<a href=\"\u{a0}#y\">x</a>",
            '<map name="m"><area href="https://example.org/" target="_top" shape="rect" coords="0,0,9,9"></map>',
            '<table><tr><td><p><a href="https://example.org/">unclosed',
            '<details><summary><a href="https://example.org/" target="_self">x</a></summary></details>',
            '<a href="https://example.org/"><div><a href="https://example.net/" target="_top">in</a></div></a>',
        ]);
    }

    /** Every a and area in $html, as its tag */
    private function assertEveryLinkLeaves(string $html): void
    {
        preg_match_all('~<(?:a|area)\b[^>]*>~i', $html, $m);
        $this->assertNotEmpty($m[0], $html);
        foreach ($m[0] as $tag) {
            $this->assertSame(1, preg_match_all('~\starget\s*=~i', $tag), $tag);
            $this->assertSame(1, preg_match_all('~\srel\s*=~i', $tag), $tag);
            $this->assertStringContainsString(' target="_blank"', $tag);
            $this->assertStringContainsString(' rel="noopener noreferrer"', $tag);
        }
    }

    #[DataProvider('linksThatLeave')]
    public function testSanitizerOpensEveryLinkOutsideTheFrame(string $in): void
    {
        $this->assertEveryLinkLeaves(Telaen_core::sanitizeHTML($in));
    }

    public static function linksThatStay(): array
    {
        return array_map(fn ($h) => [$h], [
            '<a href="#top">x</a>', '<a href="#top" target="_top" rel="opener">x</a>', '<a href="#">x</a>',
            '<a href=" #top" TARGET=_parent>x</a>', "<a href=\"\t\n#top\">x</a>", '<a href="#a:b?c">x</a>',
            '<a href="https://example.org/" href="#top">x</a>',
            '<map name="m"><area href="#top" target="_top" coords="0,0,9,9"></map>',
        ]);
    }

    #[DataProvider('linksThatStay')]
    public function testSanitizerLeavesAJumpWithinTheMailInPlace(string $in): void
    {
        $out = Telaen_core::sanitizeHTML($in);
        $this->assertMatchesRegularExpression('~<(a|area) [^>]*href="#~', $out);
        $this->assertDoesNotMatchRegularExpression('~\s(target|rel)=~i', $out);
    }

    /** Without an address, as the sanitizer leaves one written with an entity, there is no link */
    public function testSanitizerGivesAnAnchorThatIsNoLinkNothing(): void
    {
        $this->assertSame('<a name="n" id="n">x</a><a>y</a><a>z</a>',
            Telaen_core::sanitizeHTML('<a name="n" target="_top" rel="opener">x</a><a>y</a><a href="&#35;top" target="_top">z</a>'));
    }

    /** Nothing but a and area takes the browser somewhere once these are gone */
    public function testSanitizerLeavesNoOtherWayOutOfTheFrame(): void
    {
        $out = Telaen_core::sanitizeHTML('<base href="https://example.org/" target="_top"><meta http-equiv="refresh" content="0;url=https://example.org/">'
            .'<form action="https://example.org/" target="_top"><input type="submit"><button>go</button></form>'
            .'<svg><a xlink:href="https://example.org/">s</a></svg><math href="https://example.org/"><mi href="https://example.org/">m</mi></math>'
            .'<isindex action="https://example.org/"><frameset><frame src="https://example.org/"></frameset>kept');
        $this->assertDoesNotMatchRegularExpression('~<(base|meta|form|input|svg|math|mi|frame|frameset)\b|\s(action|href|xlink:href)=~i', $out);
        $this->assertStringContainsString('kept', $out);
    }

    public function testEveryLinkOfAShownHtmlMessageLeavesTheFrame(): void
    {
        $msg = $this->parsedText("Content-Type: text/html\n\n<a href=\"https://example.org/\">a</a>"
            ."<map name=\"m\"><area href=\"https://example.org/\" target=\"_top\" coords=\"0,0,9,9\"></map>\n");
        $html = $this->tln->renderBody($msg);
        $this->assertSame(2, preg_match_all('~<(?:a|area)\b~', $html));
        $this->assertEveryLinkLeaves($html);
    }

    /** An address at the start of a text is made a link by another rule than one further on */
    public static function firstAddresses(): array
    {
        // an https address at the very start is not made a link at all
        return [['http://example.org/a', 4], ['https://example.org/a', 3], ['www.example.org', 4], ['bob@example.org', 4]];
    }

    #[DataProvider('firstAddresses')]
    public function testEveryLinkOfAShownTextMessageLeavesTheFrame(string $first, int $links): void
    {
        $msg = $this->parsedText("Content-Type: text/plain\n\n$first\n see http://example.org/b and www.example.net\n or eve@example.net\n");
        $html = $this->tln->renderBody($msg);
        $this->assertSame($links, preg_match_all('~<a\b~', $html), $html);
        $this->assertEveryLinkLeaves($html);
    }

    public function testSanitizerKeepsOrdinaryMarkup(): void
    {
        $this->assertSame(
            '<table><tr><td><a href="https://example.org/?a=1&amp;b=2" target="_blank" rel="noopener noreferrer">x</a></td></tr></table>',
            trim(Telaen_core::sanitizeHTML('<html><head><style>td{color:red}</style></head><body><table><tr><td><a href="https://example.org/?a=1&b=2">x</a></td></tr></table></body></html>'))
        );
        $this->assertSame('', Telaen_core::sanitizeHTML(''));
    }

    /** A message given as text, parsed */
    private function parsedText(string $raw): array
    {
        $file = $this->dir.'_tmp/raw'.bin2hex(random_bytes(4));
        file_put_contents($file, "From: a@b.c\nSubject: s\nMIME-Version: 1.0\n".$raw);

        return $this->parsed($file);
    }

    public static function brokenBytes(): array
    {
        return [["<svg/onload=x()//-\xff>"], ["<img/src=\"x\"onerror=\"x()\"/x-\xff>"], ["<script/x-\xff>x()</script/x-\xff>"],
            ["<meta/http-equiv=\"refresh\"content=\"0;url=//evil\"/x-\xff>"], ['<x-y onclick=x()>a</x-y>']];
    }

    #[DataProvider('brokenBytes')]
    public function testSanitizerIsNotFooledByBrokenUtf8(string $in): void
    {
        $this->assertDoesNotMatchRegularExpression('/<\s*(svg|img[^>]*onerror|script|meta|x-y)/i', Telaen_core::sanitizeHTML($in));
    }

    public function testAddressesWithoutAHostAreDropped(): void
    {
        $out = Telaen_core::sanitizeHTML('<img src="folders.php?empty=inbox"><a href="/logout.php">a</a><a href="?x">b</a>'
            .'<a href="#top">c</a><img src="https://example.org/i.png" alt="i"><a href="mailto:a@b.c">d</a><br><td background="x.php">e</td>');
        $this->assertDoesNotMatchRegularExpression('/\.php|\?x/', $out);
        foreach (['href="#top"', 'src="https://example.org/i.png"', 'href="mailto:a@b.c"', '<br />'] as $keep) {
            $this->assertStringContainsString($keep, $out);
        }
    }

    /** The editor takes data-mce-href and the like in place of the attributes that are shown */
    public function testSanitizerDropsDataAttributes(): void
    {
        $this->assertSame(
            '<a href="https://example.org/" target="_blank" rel="noopener noreferrer">x</a><img src="https://example.org/i.png" alt="i" /><span class="c">kept</span>',
            Telaen_core::sanitizeHTML('<a href="https://example.org/" data-mce-href="javascript:x()" DATA-MCE-HREF=x>x</a>'
                .'<img src="https://example.org/i.png" alt="i" data-mce-src=\'https://evil.example/\' data-x="1" />'
                .'<span class="c" data-mce-style="display:none" data-mce-type="bookmark">kept</span>')
        );
    }

    public static function oddNames(): array
    {
        return array_map(fn ($name) => [$name], ['@data-mce-href', 'x"data-mce-href', '!data-mce-href', '.data-mce-href',
            ";data-mce-href", "\u{a0}data-mce-href", '@data-mce-type!onerror', 'data-mce-type!onerror', '@onerror']);
    }

    /** The editor reads the data-mce- or on... part of such a name */
    #[DataProvider('oddNames')]
    public function testSanitizerDropsAttributesWithOddNames(string $name): void
    {
        $out = Telaen_core::sanitizeHTML('<a href="https://example.org/" '.$name.'="https://evil.example/">x</a>');
        $this->assertSame('<a href="https://example.org/" target="_blank" rel="noopener noreferrer">x</a>', $out);
    }

    public function testSanitizerKeepsNamesWithColonsAndHyphens(): void
    {
        $this->assertSame(
            '<p xml:lang="en" aria-label="a" title="t">x</p>',
            Telaen_core::sanitizeHTML('<p xml:lang="en" aria-label="a" TITLE="t">x</p>')
        );
    }

    public function testSanitizerCommentsAndSize(): void
    {
        $out = Telaen_core::sanitizeHTML('<p>one</p><!-- <style> --><p>two</p><style>a{}</style><p>three</p>');
        $this->assertSame('<p>one</p><p>two</p><p>three</p>', $out);
        $big = Telaen_core::sanitizeHTML('<style>'.str_repeat('a', 1200000).'</style><p>end</p>');
        $this->assertStringContainsString('<p>end</p>', $big);
    }

    public static function awkwardMessages(): array
    {
        $part = fn ($type, $text) => "--b\nContent-Type: $type\n\n$text\n\n";
        $multi = fn ($sub, ...$parts) => "Content-Type: multipart/$sub; boundary=b\n\n".implode('', $parts)."--b--\n";
        return [
            'bounce' => [$multi('report; report-type=delivery-status', $part('text/plain', 'Not delivered'),
                $part('message/delivery-status', 'Status: 5.1.1'), $part('message/rfc822', "Subject: orig\n\noriginal")), 'Not delivered', 2],
            'read receipt' => [$multi('report; report-type=disposition-notification', $part('text/plain', 'Was read'),
                $part('message/disposition-notification', 'Disposition: displayed')), 'Was read', 1],
            'encrypted' => [$multi('encrypted', $part('application/pgp-encrypted', 'Version: 1'),
                $part('application/octet-stream', 'secret stuff')), '', 2],
            'parallel' => [$multi('parallel', $part('text/plain', 'side by side'), $part('text/plain', 'other')), 'side by side', 1],
            'invitation' => [$multi('alternative', $part('text/plain', 'plain'), $part('text/html', '<p>You are invited</p>'),
                $part('text/calendar', 'BEGIN:VCALENDAR')), 'You are invited', 1],
            'image only' => ["Content-Type: image/png; name=x.png\nContent-Transfer-Encoding: base64\n\niVBORw0KGgo=\n", '', 1],
            'image first' => [$multi('mixed', $part('image/png; name=x.png', 'binary'), $part('text/plain', 'after it')), 'after it', 1],
            'unknown charset' => ["Content-Type: text/plain; charset=x-made-up\n\nhello\n", 'hello', 0],
            'undeclared latin-1' => ["Content-Type: text/html\n\n<p>caf\xe9</p>\n", "caf\u{e9}", 0],
            'charset on the outside' => ["Content-Type: multipart/mixed; charset=iso-8859-1; boundary=b\n\n"
                .$part('text/plain; charset=utf-8', "caf\u{e9}")."--b--\n", "caf\u{e9}", 0],
            'no content at all' => ["\n", '', 0],
        ];
    }

    #[DataProvider('awkwardMessages')]
    public function testAwkwardMessagesAreShown(string $raw, string $text, int $attachments): void
    {
        $msg = $this->parsedText($raw);
        $this->assertStringContainsString($text, $this->tln->bodyText($msg));
        $this->assertStringContainsString($text, html_entity_decode($this->tln->renderBody($msg)));
        $this->assertStringNotContainsString('PNG', $this->tln->bodyText($msg));
        $files = $this->tln->tdb->getAttachments($msg);
        $this->assertCount($attachments, $files);
        foreach ($files as $a) {
            $this->assertNotSame('', $a['name']);
            $this->assertFileExists($this->tln->getPath($a, '_attachments')[0]);
        }
    }

    public function testFirstNameWithASeparatorInsideTheAddress(): void
    {
        $this->assertSame("x');y", $this->tln->getFirstOfNames("<x');y>")[0]['mail']);
        $this->assertSame('a@b.c', $this->tln->getFirstOfNames('a@b.c, d@e.f')[0]['mail']);
    }
}
