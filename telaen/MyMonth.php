<?php

/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/

namespace Telaen;

/**
 * MyMonth - one calendar month and its events
 * @package Telaen
 * @author Jim Jagielski (jimjag) <jimjag@gmail.com>
 */
class MyMonth
{
    private $_month = 0;
    private $_year = 0;
    private $_mymonth;
    private $_firstday;
    private $_lastday;
    private $_today;
    private $_pmonth;
    private $_pyear;
    private $_nmonth;
    private $_nyear;
    private $_edir;
    private $_store;
    private $_perm = 0750;

    /**
     * Initialize
     * @param string $udatafolder
     * @param integer $year  year
     * @param integer $month month
     * @return void
     */
    public function __construct($udatafolder, $perm = 0750, $year = 0, $month = 0)
    {
        $this->_perm = $perm;
        $month = intval($month);
        $year = intval($year);
        if (($month <= 0) || ($month >= 13) || ($year <= 2009) || $year >= 2050) {
            $this->_mymonth = getdate();
            $month = $this->_mymonth['mon'];
            $year = $this->_mymonth['year'];
        } else {
            $this->_mymonth = getdate(mktime(0, 0, 0, $month, 1, $year));
        }
        $fom = gmmktime(0, 0, 0, $this->_mymonth['mon'], 1, $this->_mymonth['year']);
        $this->_firstday = (int) gmdate('w', $fom);
        $this->_lastday = gmdate('t', $fom);
        $this->_today = getdate();
        $this->_month = $month;
        $this->_year = $year;
        $this->_pyear = $this->_nyear = $this->_year;
        $this->_pmonth = $this->_month - 1;
        if ($this->_pmonth <= 0) {
            $this->_pmonth = 12;
            $this->_pyear--;
        }
        $this->_nmonth = $this->_month + 1;
        if ($this->_nmonth >= 13) {
            $this->_nmonth = 1;
            $this->_nyear++;
        }
        $this->_edir = $udatafolder."/calendar/{$this->_year}/{$this->_month}";
        $this->_store = new EventStore($this->_edir.'/events.ics');
    }

    /**
     * The calendar month as data. Weeks start on Sunday; a cell outside the month is null.
     * The text of an event is HTML, sanitized when it was saved.
     * @return array{month: string, mon: int, year: int, prev: array, next: array, today: array, weeks: array}
     */
    public function monthData(): array
    {
        $current = $this->_today['mon'] == $this->_month && $this->_today['year'] == $this->_year;
        $cells = $this->_firstday ? array_fill(0, $this->_firstday, null) : [];
        for ($day = 1; $day <= $this->_lastday; $day++) {
            $cells[] = [
                'day' => $day,
                'id' => sprintf('d_%d%02d%02d', $this->_year, $this->_month, $day),
                'today' => $current && $day == $this->_today['mday'],
                'events' => array_map(fn ($e) => [
                    'start' => "{$e[4]}:{$e[5]}",
                    'stop' => "{$e[6]}:{$e[7]}",
                    'text' => $e[3],
                ], $this->getEvent($day)),
            ];
        }

        return [
            'month' => $this->_mymonth['month'],
            'mon' => $this->_month,
            'year' => $this->_year,
            'prev' => ['mon' => $this->_pmonth, 'year' => $this->_pyear],
            'next' => ['mon' => $this->_nmonth, 'year' => $this->_nyear],
            'today' => ['mon' => $this->_today['mon'], 'year' => $this->_today['year']],
            'weeks' => array_map(fn ($week) => array_pad($week, 7, null), array_chunk($cells, 7)),
        ];
    }

    /**
     * Save calendar events
     * @return boolean
     */
    public function saveEvents()
    {
        return $this->_store->save((int) $this->_perm);
    }

    /**
     * returns [eventuid, dtstart, dtend, desc, starthour, startmin, stophour, stopmin]
     *    The eventuid always contains the date... eg: 20100311_76987 (date + the day uid)
     * @param  string $day Day
     * @return array
     */
    public function getEvent($day)
    {
        $reta = [];
        foreach ($this->_store->onDay($this->_year, $this->_month, (int) $day) as $e) {
            $reta[] = [
                $e['uid'], $e['dtstart'], $e['dtend'],
                base64_decode($e['description']),
                substr($e['dtstart'], 9, 2), substr($e['dtstart'], 11, 2),
                substr($e['dtend'], 9, 2), substr($e['dtend'], 11, 2),
            ];
        }

        return $reta;
    }

    /**
     * Create and set an event
     * @param string $day Day
     * @param string $start Start time
     * @param string $stop Stop time
     * @param string $description Description of event
     * @param string $dayuid Day ID
     * @return boolean
     */
    public function setEvent($day, $start, $stop, $description, $dayuid = "")
    {
        $ymd = sprintf('%4s%02s%02s', $this->_year, $this->_month, $day);
        if ($dayuid) {
            $eventuid = $ymd.'_'.$dayuid;
        } else {
            /* new event, new id */
            $eventuid = $ymd.uniqid('_').(string) mt_rand();
        }
        return $this->_store->set([
            'uid' => $eventuid,
            'dtstart' => $ymd.'T'.$start,
            'dtend' => $ymd.'T'.$stop,
            'description' => base64_encode($description),
        ]);
    }

    /**
     * Delete event from calendar
     * @param  string] $eventuid Event ID
     * @return boolean
     */
    public function delEvent($eventuid)
    {
        return $this->_store->delete($eventuid);
    }
}
