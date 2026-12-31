<?php

namespace Telaen\Tests;

use PHPUnit\Framework\TestCase;
use Telaen\EventStore;

class EventStoreTest extends TestCase
{
    use TempDir;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = self::makeTempDir('es');
    }

    protected function tearDown(): void
    {
        self::removeTree($this->dir);
    }

    private function fixture(): string
    {
        return file_get_contents(__DIR__.'/fixtures/events-icalcreator-2.20.2.ics');
    }

    public function testReadsFileWrittenByOldIcalcreator(): void
    {
        $events = EventStore::parse($this->fixture());
        $this->assertCount(3, $events);
        $this->assertSame('20100311_4b98a1c2d3e4f123456', $events[0]['uid']);
        $this->assertSame('20100311T071500', $events[0]['dtstart']);
        $this->assertSame('20100311T083000', $events[0]['dtend']);
        $this->assertSame('Dentist', base64_decode($events[0]['description']));
        // folded over six lines in the fixture
        $this->assertSame(
            str_repeat('A long <b>HTML</b> description, with commas; semicolons and "quotes". ', 4),
            base64_decode($events[1]['description'])
        );
        $this->assertSame("Zoë's birthday\nline two", base64_decode($events[2]['description']));
    }

    public function testParseAcceptsBareLfAndTabFolding(): void
    {
        $text = "BEGIN:VCALENDAR\nBEGIN:VEVENT\nUID:a\nDTSTART:20200101T10\n\t0000\nDTEND:20200101T110000\nDESCRIPTION:eA==\nEND:VEVENT\nEND:VCALENDAR\n";
        $events = EventStore::parse($text);
        $this->assertCount(1, $events);
        $this->assertSame('20200101T100000', $events[0]['dtstart']);
    }

    public function testParseHandlesParametersDatesAndCase(): void
    {
        $text = "begin:vevent\r\nuid:u1\r\nDTSTART;TZID=Europe/Oslo:20200102T090000\r\nDTEND;VALUE=DATE:20200103\r\nDESCRIPTION;LANGUAGE=en:a\\, b\\; c\\\\ d\\ne\r\nend:vevent\r\n"
              ."BEGIN:VEVENT\r\nUID:u2\r\nDTSTART:20200102T080000Z\r\nEND:VEVENT\r\n";
        $events = EventStore::parse($text);
        $this->assertCount(2, $events);
        $this->assertSame('20200102T090000', $events[0]['dtstart']);
        $this->assertSame('20200103T000000', $events[0]['dtend']);
        $this->assertSame("a, b; c\\ d\ne", $events[0]['description']);
        $this->assertSame('20200102T080000', $events[1]['dtstart']);
        // no DTEND: the event ends when it starts
        $this->assertSame('20200102T080000', $events[1]['dtend']);
        $this->assertSame('', $events[1]['description']);
    }

    public function testParseSkipsBrokenInput(): void
    {
        $this->assertSame([], EventStore::parse(''));
        $this->assertSame([], EventStore::parse("garbage\r\nmore garbage"));
        // no UID, no DTSTART, unterminated block, and a non-event component
        $text = "BEGIN:VEVENT\r\nDTSTART:20200101T000000\r\nEND:VEVENT\r\n"
              ."BEGIN:VEVENT\r\nUID:x\r\nEND:VEVENT\r\n"
              ."BEGIN:VEVENT\r\nUID:y\r\nDTSTART:notadate\r\nEND:VEVENT\r\n"
              ."BEGIN:VTODO\r\nUID:t\r\nDTSTART:20200101T000000\r\nEND:VTODO\r\n"
              ."BEGIN:VEVENT\r\nUID:z\r\nDTSTART:20200101T000000\r\n";
        $this->assertSame([], EventStore::parse($text));
    }

    public function testTruncatedEventDoesNotSwallowTheNextOne(): void
    {
        $text = "BEGIN:VEVENT\r\nUID:cut\r\nDTSTART:20200101T000000\r\n"
              ."BEGIN:VEVENT\r\nUID:ok\r\nDTSTART:20200102T000000\r\nBEGIN:VALARM\r\nDESCRIPTION:alarm\r\nEND:VALARM\r\nEND:VEVENT\r\n";
        $events = EventStore::parse($text);
        $this->assertSame(['ok'], array_column($events, 'uid'));
        $this->assertSame('', $events[0]['description']);
    }

    public function testEndOfAnotherComponentDoesNotCloseAnEvent(): void
    {
        $cut = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:cut\r\nDTSTART:20200101T000000\r\nEND:VCALENDAR\r\n";
        $this->assertSame([], EventStore::parse($cut));
        $this->assertSame([], EventStore::parse(str_replace('END:VCALENDAR', 'END:VEV', $cut)));
    }

    public function testUnclosedNestedComponentDoesNotLoseTheEvent(): void
    {
        $text = "BEGIN:VEVENT\r\nUID:a\r\nDTSTART:20200101T000000\r\nBEGIN:VALARM\r\nEND:VEVENT\r\n"
              ."BEGIN:VEVENT\r\nUID:b\r\nDTSTART:20200102T000000\r\nEND:VEVENT\r\n";
        $this->assertSame(['a', 'b'], array_column(EventStore::parse($text), 'uid'));
    }

    public function testSetRejectsWhatItCouldNotReadBack(): void
    {
        $s = new EventStore($this->dir.'/events.ics');
        $ok = ['uid' => 'u', 'dtstart' => '20200102T090000', 'dtend' => '20200102T100000', 'description' => ''];
        foreach (['20200102T0900', '20200102Tabc0000', '20209999T000000', '20200102T246000', '',
            "20200102T090000\r\nEND:VEVENT\r\nBEGIN:VEVENT\r\nUID:inj\r\nDTSTART:20300101T000000"] as $bad) {
            $this->assertFalse($s->set(['dtstart' => $bad] + $ok), $bad);
            $this->assertFalse($s->set(['dtend' => $bad] + $ok), $bad);
        }
        $this->assertFalse($s->set(['uid' => ''] + $ok));
        $this->assertSame([], $s->all());
        $this->assertTrue($s->set($ok));
        // a date alone and a UTC marker are normalized, as parse() does
        $this->assertTrue($s->set(['uid' => 'd', 'dtstart' => '20200103', 'dtend' => '20200103T100000Z'] + $ok));
        $this->assertSame('20200103T000000', $s->all()[1]['dtstart']);
        $this->assertSame('20200103T100000', $s->all()[1]['dtend']);
        // impossible dates in a file are skipped too
        $this->assertSame([], EventStore::parse("BEGIN:VEVENT\r\nUID:x\r\nDTSTART:20200230T000000\r\nEND:VEVENT\r\n"));
    }

    public function testFailedSaveLeavesNoTempFile(): void
    {
        mkdir($this->dir.'/taken');
        $s = new EventStore($this->dir.'/taken');   // the target is a directory
        $s->set(['uid' => 'u', 'dtstart' => '20200102T090000', 'dtend' => '20200102T100000', 'description' => '']);
        $this->assertFalse(@$s->save());
        $this->assertSame(['.', '..', 'taken'], scandir($this->dir));
    }

    public function testLongDescriptionRendersInLinearTime(): void
    {
        $desc = str_repeat('QUJD', 1000000);    // 4 MB
        $t = microtime(true);
        $text = EventStore::render([['uid' => 'u', 'dtstart' => '20200102T090000', 'dtend' => '20200102T090000', 'description' => $desc]]);
        $this->assertLessThan(2.0, microtime(true) - $t);
        $this->assertSame($desc, EventStore::parse($text)[0]['description']);
    }

    public function testRenderRoundTripsAndFoldsAt75Octets(): void
    {
        $in = [
            ['uid' => 'u1', 'dtstart' => '20200102T090000', 'dtend' => '20200102T100000',
                'description' => str_repeat('QUJD', 60)],
            ['uid' => 'u,2;x', 'dtstart' => '20200103T090000', 'dtend' => '20200103T100000',
                'description' => "Zoë, with; odd \\ chars\nand a newline"],
        ];
        $text = EventStore::render($in);
        foreach (explode("\r\n", $text) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
        }
        $this->assertStringStartsWith("BEGIN:VCALENDAR\r\nVERSION:2.0\r\n", $text);
        $this->assertStringEndsWith("END:VCALENDAR\r\n", $text);
        $this->assertSame($in, EventStore::parse($text));
    }

    public function testFoldingNeverSplitsAMultibyteCharacter(): void
    {
        $desc = str_repeat('é', 200);
        $text = EventStore::render([['uid' => 'u', 'dtstart' => '20200102T090000', 'dtend' => '20200102T090000', 'description' => $desc]]);
        foreach (explode("\r\n", $text) as $line) {
            $this->assertTrue(mb_check_encoding($line, 'UTF-8'));
            $this->assertLessThanOrEqual(75, strlen($line));
        }
        $this->assertSame($desc, EventStore::parse($text)[0]['description']);
    }

    public function testMissingFileIsAnEmptyStore(): void
    {
        $s = new EventStore($this->dir.'/nope/events.ics');
        $this->assertSame([], $s->all());
        $this->assertSame([], $s->onDay(2020, 1, 1));
    }

    public function testSetReplaceDeleteSaveReload(): void
    {
        $path = $this->dir.'/sub/dir/events.ics';
        $s = new EventStore($path);
        $s->set(['uid' => 'b', 'dtstart' => '20200102T140000', 'dtend' => '20200102T150000', 'description' => 'two']);
        $s->set(['uid' => 'a', 'dtstart' => '20200102T090000', 'dtend' => '20200102T100000', 'description' => 'one']);
        $s->set(['uid' => 'c', 'dtstart' => '20200105T090000', 'dtend' => '20200105T100000', 'description' => 'other day']);
        $s->set(['uid' => 'b', 'dtstart' => '20200102T080000', 'dtend' => '20200102T083000', 'description' => 'two again']);
        $this->assertCount(3, $s->all());
        $this->assertSame(['b', 'a'], array_column($s->onDay(2020, 1, 2), 'uid'));
        $this->assertTrue($s->delete('a'));
        $this->assertFalse($s->delete('a'));
        $s->save(0750);
        $this->assertFileExists($path);

        $t = new EventStore($path);
        $this->assertSame(['b', 'c'], array_column($t->all(), 'uid'));
        $this->assertSame('two again', $t->onDay(2020, 1, 2)[0]['description']);
        $this->assertSame([], $t->onDay(2020, 1, 3));
    }

    public function testOnDayCoversMultiDayEventsAndSortsByStart(): void
    {
        $s = new EventStore($this->dir.'/events.ics');
        $s->set(['uid' => 'late', 'dtstart' => '20200110T180000', 'dtend' => '20200110T190000', 'description' => '']);
        $s->set(['uid' => 'span', 'dtstart' => '20200109T220000', 'dtend' => '20200111T010000', 'description' => '']);
        $s->set(['uid' => 'early', 'dtstart' => '20200110T060000', 'dtend' => '20200110T070000', 'description' => '']);
        $this->assertSame(['span', 'early', 'late'], array_column($s->onDay(2020, 1, 10), 'uid'));
        $this->assertSame(['span'], array_column($s->onDay(2020, 1, 11), 'uid'));
        $this->assertSame([], $s->onDay(2020, 1, 12));
        $this->assertSame([], $s->onDay(2020, 1, 8));
    }

    public function testOldFixtureSelectsSameDayAsIcalcreatorDid(): void
    {
        $path = $this->dir.'/events.ics';
        file_put_contents($path, $this->fixture());
        $s = new EventStore($path);
        // old iCalcreator's selectComponents(2010, 3, 11) returned these two, in this order
        $this->assertSame(
            ['20100311_4b98a1c2d3e4f123456', '20100311_4b98a1c2d3e4f999'],
            array_column($s->onDay(2010, 3, 11), 'uid')
        );
    }
}
