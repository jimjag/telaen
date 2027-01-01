<?php

namespace Telaen\Tests;

use PHPUnit\Framework\TestCase;
use Telaen\MyMonth;

class MyMonthTest extends TestCase
{
    use TempDir;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = self::makeTempDir('mm');
    }

    protected function tearDown(): void
    {
        self::removeTree($this->dir);
    }

    public function testEmptyMonth(): void
    {
        $m = new MyMonth($this->dir, 0750, 2020, 2);
        $this->assertSame([], $m->getEvent(1));
        $html = $m->monthAsTable();
        // 1 Feb 2020 is a Saturday, and 2020 is a leap year
        $this->assertStringContainsString("<td class='blankday' colspan='6'>", $html);
        $this->assertStringContainsString("id='d_20200229'", $html);
        $this->assertStringNotContainsString("id='d_20200230'", $html);
        $this->assertStringContainsString('February - 2020', $html);
        $this->assertStringContainsString('replaceCal(1, 2020)', $html);
        $this->assertStringContainsString('replaceCal(3, 2020)', $html);
    }

    public function testYearRollover(): void
    {
        $html = (new MyMonth($this->dir, 0750, 2020, 12))->monthAsTable();
        $this->assertStringContainsString('replaceCal(11, 2020)', $html);
        $this->assertStringContainsString('replaceCal(1, 2021)', $html);
        $html = (new MyMonth($this->dir, 0750, 2021, 1))->monthAsTable();
        $this->assertStringContainsString('replaceCal(12, 2020)', $html);
    }

    public function testOutOfRangeFallsBackToCurrentMonth(): void
    {
        $html = (new MyMonth($this->dir, 0750, 1999, 13))->monthAsTable();
        $this->assertStringContainsString(date('F').' - '.date('Y'), $html);
    }

    public function testSetSaveReloadReplaceDelete(): void
    {
        $m = new MyMonth($this->dir, 0750, 2020, 2);
        $m->setEvent(5, '093000', '101500', '<b>Standup</b>');
        $m->setEvent(5, '080000', '083000', 'Earlier');
        $m->saveEvents();
        $this->assertFileExists($this->dir.'/calendar/2020/2/events.ics');

        $m = new MyMonth($this->dir, 0750, 2020, 2);
        $ev = $m->getEvent(5);
        $this->assertCount(2, $ev);
        $this->assertSame(['20200205T080000', '20200205T083000', 'Earlier', '08', '00', '08', '30'], array_slice($ev[0], 1));
        $this->assertSame(['20200205T093000', '20200205T101500', '<b>Standup</b>', '09', '30', '10', '15'], array_slice($ev[1], 1));
        $this->assertMatchesRegularExpression('/^20200205_[0-9a-f]+\d+$/', $ev[1][0]);
        $this->assertSame([], $m->getEvent(6));

        // event.php passes back the part of the uid after "YYYYMMDD_"
        $dayuid = substr($ev[1][0], 9);
        $m->setEvent(5, '110000', '120000', 'Moved', $dayuid);
        $m->delEvent($ev[0][0]);
        $m->saveEvents();

        $m = new MyMonth($this->dir, 0750, 2020, 2);
        $ev2 = $m->getEvent(5);
        $this->assertCount(1, $ev2);
        $this->assertSame($ev[1][0], $ev2[0][0]);
        $this->assertSame('Moved', $ev2[0][3]);
        $this->assertSame('11', $ev2[0][4]);
        $html = $m->monthAsTable();
        $this->assertMatchesRegularExpression("/<td id='d_20200205' class='evt'>/", $html);
        $this->assertStringContainsString('11:00 am ==> 12:00 pm', $html);
        $this->assertStringContainsString('Moved</div>', $html);
    }

    public function testMidnightAndNoonOnATwelveHourClock(): void
    {
        $m = new MyMonth($this->dir, 0750, 2020, 2);
        $m->setEvent(5, '001500', '123000', 'Long');
        $m->saveEvents();
        $this->assertStringContainsString('12:15 am ==> 12:30 pm', $m->monthAsTable());
    }

    public function testMonthDataLaysOutTheWeeks(): void
    {
        // 1 July 2026 is a Wednesday, 31 July a Friday
        $data = (new MyMonth($this->dir, 0750, 2026, 7))->monthData();
        $this->assertSame(['July', 7, 2026], [$data['month'], $data['mon'], $data['year']]);
        $this->assertCount(5, $data['weeks']);
        foreach ($data['weeks'] as $week) {
            $this->assertCount(7, $week);
            $this->assertTrue(array_is_list($week));
        }
        $this->assertSame([null, null, null], array_slice($data['weeks'][0], 0, 3));
        $this->assertSame(['day' => 1, 'id' => 'd_20260701', 'today' => false, 'events' => []], $data['weeks'][0][3]);
        $this->assertSame(31, $data['weeks'][4][5]['day']);
        $this->assertNull($data['weeks'][4][6]);
    }

    public function testMonthDataOfWholeWeeksAndOfALeapYear(): void
    {
        // February 2015 starts on a Sunday and ends on a Saturday
        $weeks = (new MyMonth($this->dir, 0750, 2015, 2))->monthData()['weeks'];
        $this->assertCount(4, $weeks);
        $this->assertNotContains(null, array_merge(...$weeks));

        $days = array_filter(array_merge(...(new MyMonth($this->dir, 0750, 2028, 2))->monthData()['weeks']));
        $this->assertSame(range(1, 29), array_column($days, 'day'));
        $this->assertSame('d_20280229', end($days)['id']);
    }

    public function testMonthDataFlagsTodayInTheCurrentMonthOnly(): void
    {
        $flagged = fn (array $data) => array_column(array_filter(array_merge(...$data['weeks']), fn ($d) => $d && $d['today']), 'id');
        $now = (new MyMonth($this->dir))->monthData();
        $this->assertSame([date('\\d_Ymd')], $flagged($now));
        $this->assertSame(['mon' => (int) date('n'), 'year' => (int) date('Y')], $now['today']);

        // the same month of another year, and another month
        $year = (int) date('Y') + 1;
        foreach ([[$year, (int) date('n')], [2020, 2]] as [$y, $m]) {
            $other = (new MyMonth($this->dir, 0750, $y, $m))->monthData();
            $this->assertSame([], $flagged($other));
            $this->assertSame($now['today'], $other['today']);
        }
    }

    public function testMonthDataAcrossTheYearEnd(): void
    {
        $jan = (new MyMonth($this->dir, 0750, 2021, 1))->monthData();
        $this->assertSame(['mon' => 12, 'year' => 2020], $jan['prev']);
        $this->assertSame(['mon' => 2, 'year' => 2021], $jan['next']);
        $dec = (new MyMonth($this->dir, 0750, 2020, 12))->monthData();
        $this->assertSame(['mon' => 11, 'year' => 2020], $dec['prev']);
        $this->assertSame(['mon' => 1, 'year' => 2021], $dec['next']);
    }

    public function testMonthDataListsTheEventsOfADayInTimeOrder(): void
    {
        $m = new MyMonth($this->dir, 0750, 2020, 2);
        $m->setEvent(5, '143000', '151500', '<b>Later</b>');
        $m->setEvent(5, '000500', '083000', 'Earlier');
        $this->assertTrue($m->saveEvents());

        $days = array_column(array_filter(array_merge(...(new MyMonth($this->dir, 0750, 2020, 2))->monthData()['weeks'])), null, 'day');
        $this->assertSame([
            ['start' => '00:05', 'stop' => '08:30', 'text' => 'Earlier'],
            ['start' => '14:30', 'stop' => '15:15', 'text' => '<b>Later</b>'],
        ], $days[5]['events']);
        $this->assertSame([], $days[4]['events']);
        $this->assertSame([], $days[6]['events']);
    }

    public function testSaveSaysWhenItCannotWrite(): void
    {
        file_put_contents($this->dir.'/calendar', 'in the way');
        $m = new MyMonth($this->dir, 0750, 2020, 2);
        $m->setEvent(5, '093000', '101500', 'Lost');
        $this->assertFalse($m->saveEvents());
    }

    public function testReadsCalendarWrittenByOldIcalcreator(): void
    {
        mkdir($this->dir.'/calendar/2010/3', 0700, true);
        copy(__DIR__.'/fixtures/events-icalcreator-2.20.2.ics', $this->dir.'/calendar/2010/3/events.ics');
        $m = new MyMonth($this->dir, 0750, 2010, 3);
        $ev = $m->getEvent(11);
        $this->assertCount(2, $ev);
        $this->assertSame(
            ['20100311_4b98a1c2d3e4f123456', '20100311T071500', '20100311T083000', 'Dentist', '07', '15', '08', '30'],
            $ev[0]
        );
        $this->assertSame('14', $ev[1][4]);
        $this->assertSame("Zoë's birthday\nline two", $m->getEvent(25)[0][3]);
        $this->assertSame([], $m->getEvent(12));
    }
}
