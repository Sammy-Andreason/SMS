<?php

declare(strict_types=1);

namespace App\Platform\Audit;

use Closure;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;

/**
 * Where the code that is writing an audit event is running: which kind of request, or inside which queued job.
 *
 * The channel ('api' or 'web') is set per request by AssignRequestContext, in hidden Context. Whether a queued
 * job is running is tracked here from the queue events, per job object, because a worker handles many jobs in
 * one process and the dispatching request's channel travels in the job payload (the job must still say "job").
 */
final class AuditContext
{
    public const string CHANNEL_KEY = 'audit.channel';

    /** @var array<int, true> running jobs, by object id */
    private static array $jobs = [];

    /** How deep in asSystem() the code is running. */
    private static int $system = 0;

    public static function listen(): void
    {
        Event::listen(JobProcessing::class, fn (JobProcessing $event) => self::started($event->job));

        foreach ([JobProcessed::class, JobFailed::class, JobExceptionOccurred::class] as $ended) {
            // A job that throws and is retried raises only JobExceptionOccurred, so all three end it.
            Event::listen($ended, fn (JobProcessed|JobFailed|JobExceptionOccurred $event) => self::ended($event->job));
        }
    }

    public static function inJob(): bool
    {
        return self::$jobs !== [];
    }

    /**
     * Runs $work as the system: what it audits has no actor and no role, whoever's request it happens to run in (a
     * change that falls due by the calendar, such as a leaving day that has passed, is nobody's act). Nests.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $work
     * @return TReturn
     */
    public static function asSystem(Closure $work): mixed
    {
        self::$system++;

        try {
            return $work();
        } finally {
            self::$system--;
        }
    }

    public static function isSystem(): bool
    {
        return self::$system > 0;
    }

    private static function started(Job $job): void
    {
        self::$jobs[spl_object_id($job)] = true;
    }

    private static function ended(Job $job): void
    {
        unset(self::$jobs[spl_object_id($job)]);
    }
}
