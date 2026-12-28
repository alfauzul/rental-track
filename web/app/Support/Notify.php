<?php

namespace App\Support;

use App\Hr\Hr;
use App\Models\Machine;
use App\Models\RentalJob;
use App\Models\Staff;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Notifications (update-47): each person turns them on or off and picks the kinds they want
 * (Profile > Notifications). Each one goes to the bell list in the app, and as a phone or computer
 * alert to every device where the person allowed alerts. The person who did the action is not told,
 * except for the kinds in TELLS_ACTOR.
 * A kind is offered only to people who can see its module (accounts ones only with Accounts access).
 */
class Notify
{
    /** kind => [group, label on the settings page, module needed to receive it] */
    public const TYPES = [
        'rental_new' => ['Rental job', 'New rental job created', 'rental'],
        'rental_deleted' => ['Rental job', 'Rental job deleted', 'rental'],
        'mob_done' => ['MOB / DEMOB', 'Machine mobilized', 'move'],
        'demob_done' => ['MOB / DEMOB', 'Machine demobilized', 'move'],
        'accounts' => ['Account status', 'Invoice, credit note or backcharge issued, payment received', 'accounts'],
        'accounts_deleted' => ['Account status', 'Invoice, credit note, backcharge or payment deleted', 'accounts'],
        'pma_expiring' => ['PMA status', 'PMA expiring (daily countdown from 7 days)', 'service'],
        'pma_renewed' => ['PMA status', 'PMA renewed', 'service'],
        'service_call_new' => ['Service Call', 'Service call created', 'service'],
        'service_call_closed' => ['Service Call', 'Service call closed', 'service'],
        'report_completed' => ['PM reports', 'PM, PDI or receiving inspection completed', 'service'],
        // HR (update-64): sent only to the person concerned, see App\Hr\Hr::tell().
        'hr_request' => ['HR', 'Leave, time off or timesheet waiting for my approval', 'hr_boss'],
        'hr_decision' => ['HR', 'My leave, time off or timesheet approved or rejected', 'hr'],
    ];

    /**
     * Kinds that also go to the person who did it, as a confirmation (zul 27 Dec; deletions since update-107).
     * Emails still leave them out.
     */
    public const TELLS_ACTOR = ['accounts', 'accounts_deleted', 'rental_deleted'];

    /** Kinds only people with Accounts access receive: amounts may stay in the text. */
    private const WITH_AMOUNTS = ['accounts', 'accounts_deleted'];

    /** Bell list entries older than this are cleared by the daily run. */
    public const KEEP_DAYS = 60;

    /** Pushes waiting to go out once the page has been sent to the browser. */
    private static array $outbox = [];

    private static ?int $hookedApp = null;

    /**
     * The person's own bell list. Accounts entries show only while they have Accounts access (zul 28 Dec): ones received
     * before the access was taken away are hidden, not deleted, so they are back if the access is given again.
     */
    public static function listFor(Staff $staff): Builder
    {
        return DB::table('user_notifications')->where('staff_id', $staff->id)
            ->when(! Access::allows($staff, 'accounts'), fn ($q) => $q->whereNotIn('type', self::WITH_AMOUNTS));
    }

    /** Unread count for the bell (counted once per page). */
    public static function unread(Staff $staff): int
    {
        $attrs = request()->attributes;
        if (! $attrs->has('rt-unread')) {
            $attrs->set('rt-unread', self::listFor($staff)->whereNull('read_at')->count());
        }

        return $attrs->get('rt-unread');
    }

    /** @return array<string> the kinds this person may receive (module access) */
    public static function allowedTypes(Staff $staff): array
    {
        $levels = Access::levelsFor($staff);

        return array_keys(array_filter(self::TYPES, fn ($t) => match ($t[2]) {
            'hr' => Hr::isMember($staff),
            'hr_boss' => Hr::isBoss($staff),
            default => ($levels[$t[2]] ?? 'none') !== 'none',
        }));
    }

    /** @return array<string> the kinds this person has switched off */
    public static function offTypes(Staff $staff): array
    {
        return array_values(array_filter(explode(',', (string) $staff->notify_off)));
    }

    public static function wants(Staff $staff, string $type): bool
    {
        return (bool) ($staff->notify_enabled ?? true)
            && in_array($type, self::allowedTypes($staff), true)
            && ! in_array($type, self::offTypes($staff), true);
    }

    /**
     * Tells everyone who wants this kind. $ref groups repeats of the same thing (e.g. one PMA
     * countdown per machine): a new one replaces the older entry in the bell list and on the phone.
     */
    public static function send(string $type, string $title, ?string $body, ?string $url, ?Staff $actor = null, ?string $ref = null): int
    {
        if (! in_array($type, self::WITH_AMOUNTS, true) && $body !== null) {
            $body = Money::mask($body); // Goes to people without Accounts access too.
        }
        try {
            // Emails have their own settings (update-84). The PMA countdown goes out as one list: see EmailNotices::pmaExpiring().
            if ($type !== 'pma_expiring') {
                EmailNotices::event($type, $title, $body, $url, $actor);
            }
        } catch (\Throwable $e) {
            Log::error('Email for '.$type.' failed: '.$e->getMessage());
        }
        try {
            $people = Staff::where('active', true)->where('notify_enabled', true)
                ->when($actor && ! in_array($type, self::TELLS_ACTOR, true), fn ($q) => $q->where('id', '!=', $actor->id))->get()
                ->filter(fn (Staff $s) => self::wants($s, $type));

            return self::sendTo($people, $type, $title, $body, $url, $ref);
        } catch (\Throwable $e) {
            // A notification must never stop the work it is about.
            Log::error('Notify '.$type.' failed: '.$e->getMessage());

            return 0;
        }
    }

    /** Tells exactly these people (already checked with wants()). @param iterable<Staff> $people */
    public static function sendTo(iterable $people, string $type, string $title, ?string $body, ?string $url, ?string $ref = null): int
    {
        try {
            $ids = collect($people)->pluck('id')->all();
            if (! $ids) {
                return 0;
            }
            $now = now();
            DB::transaction(function () use ($ids, $type, $ref, $title, $body, $url, $now) {
                if ($ref) {
                    DB::table('user_notifications')->whereIn('staff_id', $ids)->where('type', $type)->where('ref', $ref)->delete();
                }
                DB::table('user_notifications')->insert(array_map(fn ($id) => [
                    'staff_id' => $id, 'type' => $type, 'ref' => $ref, 'title' => mb_substr($title, 0, 255),
                    'body' => $body !== null ? mb_substr($body, 0, 1000) : null, 'url' => $url, 'created_at' => $now,
                ], $ids));
            });

            self::$outbox[] = ['ids' => $ids, 'type' => $type, 'ref' => $ref, 'msg' => [
                'title' => $title, 'body' => (string) $body, 'url' => $url ?: route('notifications'),
                'tag' => $ref ? $type.':'.$ref : null,
            ]];
            self::hookFlush();

            return count($ids);
        } catch (\Throwable $e) {
            // A notification must never stop the work it is about.
            Log::error('Notify '.$type.' failed: '.$e->getMessage());

            return 0;
        }
    }

    /** Sends the queued pushes. Web pages: after the page is sent. Daily run: at the end. */
    public static function flush(): void
    {
        $box = self::$outbox;
        self::$outbox = [];
        foreach ($box as $n) {
            try {
                $subs = DB::table('push_subscriptions')->whereIn('staff_id', $n['ids'])->get();
                // Each person's unread count goes with the message (app icon badge where the phone supports it).
                $people = Staff::whereIn('id', $subs->pluck('staff_id')->unique())->get()->keyBy('id');
                foreach ($subs->groupBy('staff_id') as $staffId => $list) {
                    $unread = isset($people[$staffId]) ? self::listFor($people[$staffId])->whereNull('read_at')->count() : 0;
                    WebPush::send($list, $n['msg'] + ['badge' => $unread], $n['msg']['tag']);
                }
            } catch (\Throwable $e) {
                Log::error('Push for '.$n['type'].' failed: '.$e->getMessage());
            }
        }
    }

    private static function hookFlush(): void
    {
        if (self::$hookedApp === spl_object_id(app())) {
            return;
        }
        self::$hookedApp = spl_object_id(app());
        app()->terminating(function () {
            self::$hookedApp = null;
            self::flush();
        });
    }

    // ---- The events -------------------------------------------------------------------------------

    /** An accounts entry was deleted (update-107). $what is e.g. "Backcharge"; $line is any row with machine_unit_id and client_name. */
    public static function accountsDeleted(string $what, Model $line, ?RentalJob $job, float $amount, string $url, Staff $by, ?string $more = null): void
    {
        self::send('accounts_deleted', $what.' for '.($line->machine_unit_id ?: 'a machine').' deleted by '.$by->name,
            implode(' · ', array_filter([$job?->number(), $line->client_name, 'RM '.number_format($amount, 2), $more])), $url, $by);
    }

    public static function pmaRenewed(Machine $machine, ?Staff $by): void
    {
        // The countdown for the old date is no longer true.
        DB::table('user_notifications')->where('type', 'pma_expiring')->where('ref', 'pma'.$machine->id)->delete();
        self::send('pma_renewed', 'PMA for '.$machine->unit_id.' renewed',
            'New expiry '.$machine->pma_expiry?->format('j M Y').($by ? ' · updated by '.$by->name : ''),
            route('fleet.show', $machine), $by, 'pma'.$machine->id);
    }

    /** Machines of the own fleet whose PMA expires within 7 days, soonest first. */
    public static function pmaSoon(): Collection
    {
        return Machine::query()->where('hidden', false)->where('ownership', 'own_fleet')->whereNotNull('pma_expiry')
            ->whereBetween('pma_expiry', [today()->toDateString(), today()->addDays(7)->toDateString()])
            ->orderBy('pma_expiry')->orderBy('unit_id')->get();
    }

    public static function pmaWhen(Machine $m): string
    {
        $days = (int) today()->diffInDays($m->pma_expiry, false);

        return match (true) {
            $days <= 0 => 'today',
            $days === 1 => 'tomorrow',
            default => "in $days days",
        };
    }

    /**
     * Daily run: one alert per machine whose PMA expires within 7 days (7, 6, ... 1, today).
     * Runs once a day even if the daily task is started twice. Also clears old bell entries.
     */
    public static function daily(): int
    {
        DB::table('user_notifications')->where('created_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
        if (DB::table('app_settings')->where('name', 'notify_pma_last_run')->value('value') === today()->toDateString()) {
            return 0;
        }
        Settings::set('notify_pma_last_run', today()->toDateString(), 'system');

        $machines = self::pmaSoon();
        foreach ($machines as $m) {
            self::send('pma_expiring', $m->unit_id.': PMA is expiring '.self::pmaWhen($m),
                'Expires '.$m->pma_expiry->format('D, j M Y').($m->pma_no ? ' · PMA no. '.$m->pma_no : ''),
                route('fleet.show', $m), null, 'pma'.$m->id);
        }

        return $machines->count();
    }
}
