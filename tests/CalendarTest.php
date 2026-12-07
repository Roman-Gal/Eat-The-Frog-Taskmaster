<?php
namespace App\Tests;
use App\TaskSeries;
use PHPUnit\Framework\TestCase;
final class CalendarTest extends TestCase
{
    private function wall(int $at): string { return (new \DateTimeImmutable('@'.$at))->setTimezone(new \DateTimeZone('Europe/Warsaw'))->format('Y-m-d H:i P'); }
    public function testMonthlyClampsFebruaryAndRestoresOriginalDay(): void
    {
        self::assertSame('2031-02-28 09:00 +01:00', $this->wall(TaskSeries::occurrence('2031-01-31T09:00','monthly',1,'Europe/Warsaw')));
        self::assertSame('2031-03-31 09:00 +02:00', $this->wall(TaskSeries::occurrence('2031-01-31T09:00','monthly',2,'Europe/Warsaw')));
        self::assertSame('2032-02-29 09:00 +01:00', $this->wall(TaskSeries::occurrence('2032-01-31T09:00','monthly',1,'Europe/Warsaw')));
    }
    public function testCalendarKeepsLocalTimeAcrossDstAndHandlesGapsAndRepeatedTimes(): void
    {
        self::assertSame('2027-03-28 09:00 +02:00', $this->wall(TaskSeries::occurrence('2027-03-27T09:00','daily',1,'Europe/Warsaw')));
        self::assertSame('2027-03-28 03:30 +02:00', $this->wall(TaskSeries::occurrence('2027-03-27T02:30','daily',1,'Europe/Warsaw')));
        self::assertSame('2027-10-31 02:30 +02:00', $this->wall(TaskSeries::occurrence('2027-10-30T02:30','daily',1,'Europe/Warsaw')));
        self::assertSame('2027-03-28 09:00 +02:00', $this->wall(TaskSeries::occurrence('2027-03-21T09:00','weekly',1,'Europe/Warsaw')));
    }
    public function testYearlyLeapDayRestoresAfterNonLeapYear(): void
    {
        self::assertSame('2033-02-28 10:00 +01:00', $this->wall(TaskSeries::occurrence('2032-02-29T10:00','yearly',1,'Europe/Warsaw')));
        self::assertSame('2036-02-29 10:00 +01:00', $this->wall(TaskSeries::occurrence('2032-02-29T10:00','yearly',4,'Europe/Warsaw')));
    }
}
