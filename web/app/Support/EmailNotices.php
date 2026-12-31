<?php

namespace App\Support;

use App\Hr\Hr;
use App\Models\Staff;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Every email the app sends (Settings > Email notifications, update-84): on or off, who gets it by default,
 * and any extra addresses. Kept in app_settings. The bell and phone alerts are separate: see Notify.
 *
 * People reached through a default group still follow their own choices (Profile > Notifications); the extra
 * addresses were named by an admin and always get the email.
 */
class EmailNotices
{
    /** The default recipients an admin can choose from. "approver" and "requester" depend on the request. */
    public const GROUPS = [
        'approver' => 'The person\'s supervisor (HR admins if none is set)',
        'requester' => 'The person who made the request',
        'hr_admins' => 'HR admins',
        'admins' => 'Everyone with the Admin role',
        'accounts_edit' => 'Everyone with Edit access to Accounts',
        'accounts' => 'Everyone with access to Accounts',
        'rental' => 'Everyone with access to Rental jobs',
        'move' => 'Everyone with access to MOB and DEMOB',
        'service' => 'Everyone with access to Service',
        'none' => 'Nobody, only the people added below',
    ];

    /**
     * kind => [heading, name, when it is sent, default recipients to choose from (first = to start with), on to start with].
     * Kinds that are also in Notify::TYPES are sent by Notify::send() along with the bell.
     */
    public const KINDS = [
        'leave_request' => ['HR', 'Leave application', 'When someone applies for leave.', ['approver', 'hr_admins', 'none'], true],
        'leave_decision' => ['HR', 'Leave approved or rejected', 'When a leave application is decided.', ['requester', 'none'], true],
        'timeoff_request' => ['HR', 'Time off request', 'When someone asks for time off.', ['approver', 'hr_admins', 'none'], true],
        'timeoff_decision' => ['HR', 'Time off approved or rejected', 'When a time off request is decided.', ['requester', 'none'], true],
        'timesheet_request' => ['HR', 'Timesheet submission', 'When someone submits a day of their timesheet.', ['approver', 'hr_admins', 'none'], true],
        'timesheet_decision' => ['HR', 'Timesheet approved or rejected', 'When a submitted timesheet is decided.', ['requester', 'none'], true],
        'invoice_daily' => ['Accounts', 'To invoice', 'Every morning at 8 AM, and at once when a new job, an extension or a manually added invoice adds an entry: the Non-MMHE invoices due today, the late ones, and how many MMHE invoices are to be issued.', ['accounts_edit', 'admins', 'none'], true],
        'invoice_monthly' => ['Accounts', 'Monthly invoice summary', 'On the 1st at 8 AM, for the month just ended: invoiced, paid, credit notes, what is still open, and the largest overdue clients.', ['none', 'accounts_edit', 'admins'], false],
        'accounts' => ['Accounts', 'Invoice, credit note, backcharge or payment', 'Each time one is issued, or a payment is recorded.', ['admins', 'accounts', 'none'], false],
        'accounts_deleted' => ['Accounts', 'Invoice, credit note, backcharge or payment deleted', 'Each time one is deleted.', ['admins', 'accounts', 'none'], false],
        'report_completed' => ['Service', 'PM, PDI or RI report completed', 'When a PM, PDI or receiving inspection report is completed.', ['admins', 'service', 'none'], false],
        'service_call_new' => ['Service', 'Service call created', 'When a new service call is added.', ['admins', 'service', 'none'], false],
        'service_call_closed' => ['Service', 'Service call closed', 'When a service call is closed.', ['admins', 'service', 'none'], false],
        'pma_expiring' => ['Service', 'PMA expiring', 'Every morning at 8 AM: one list of the machines whose PMA expires within 7 days.', ['admins', 'service', 'none'], false],
        'pma_renewed' => ['Service', 'PMA renewed', 'When a machine gets a later PMA expiry date.', ['admins', 'service', 'none'], false],
        'rental_new' => ['Rental', 'New rental job', 'When a rental job is created.', ['admins', 'rental', 'none'], false],
        'rental_deleted' => ['Rental', 'Rental job deleted', 'When a rental job is deleted.', ['admins', 'rental', 'none'], false],
        'mob_done' => ['Rental', 'Machine mobilized', 'When a MOB is marked done.', ['admins', 'move', 'none'], false],
        'demob_done' => ['Rental', 'Machine demobilized', 'When a DEMOB is marked done.', ['admins', 'move', 'none'], false],
    ];

    /** Emails waiting to go out once the page has been sent to the browser. @var list<array{list<string>, string, string}> */
    private static array $outbox = [];

    private static ?int $hookedApp = null;

    // ---- The settings ----------------------------------------------------------------------------

    /** Name in app_settings; $part is enabled, default or to. The two invoice emails keep their names from before update-84. */
    public static function key(string $kind, string $part): string
    {
        return (str_starts_with($kind, 'invoice_') ? '' : 'email_').$kind.'_'.$part;
    }

    public static function enabled(string $kind): bool
    {
        return Settings::get(self::key($kind, 'enabled'), self::KINDS[$kind][4] ? '1' : '0') === '1';
    }

    public static function defaultGroup(string $kind): string
    {
        $saved = Settings::get(self::key($kind, 'default'));
        if (in_array($saved, self::KINDS[$kind][3], true)) {
            return $saved;
        }
        // Set before update-84, or in .env: then exactly those addresses get the daily summary, as before.
        if ($kind === 'invoice_daily' && (Settings::get(self::key($kind, 'to')) !== null || Settings::emails(config('billing.summary_to')))) {
            return 'none';
        }

        return self::KINDS[$kind][3][0];
    }

    /** The extra addresses as saved. @return list<string> */
    public static function extras(string $kind): array
    {
        return Settings::emails(Settings::get(self::key($kind, 'to')) ?? ($kind === 'invoice_daily' ? config('billing.summary_to') : null));
    }

    public static function save(string $kind, bool $on, string $group, array $extras, string $by): void
    {
        foreach (['enabled' => $on ? '1' : '0', 'default' => $group, 'to' => implode('; ', $extras)] as $part => $value) {
            Settings::set(self::key($kind, $part), $value, $by);
        }
    }

    // ---- Who gets it -----------------------------------------------------------------------------

    /** Active people in a default group. "approver" and "requester" are worked out per request, so they give nobody here. */
    public static function members(string $group): Collection
    {
        if (in_array($group, ['none', 'approver', 'requester'], true)) {
            return collect();
        }
        [$module, $level] = $group === 'accounts_edit' ? ['accounts', 'edit'] : [$group, 'view'];

        return Staff::where('active', true)->whereNotNull('email')->orderBy('name')->get()->filter(fn (Staff $s) => match ($group) {
            'admins' => $s->isAdmin(),
            'hr_admins' => Hr::isAdmin($s),
            default => Access::allows($s, $module, $level),
        })->values();
    }

    /** Emails about invoices, credit notes, backcharges and payments: never to a colleague without Accounts access (zul 28 Dec). */
    public static function needsAccounts(string $kind): bool
    {
        return self::KINDS[$kind][0] === 'Accounts';
    }

    /**
     * The extra addresses that get this email now: not those of people whose account was switched off, nor, for the
     * Accounts emails, of people without Accounts access. An address that is no staff account always gets it.
     *
     * @return list<string>
     */
    public static function extrasNow(string $kind): array
    {
        $extras = self::extras($kind);
        $left = $extras ? Staff::whereIn('email', $extras)->get()
            ->filter(fn (Staff $s) => ! $s->active || (self::needsAccounts($kind) && ! Access::allows($s, 'accounts')))
            ->map(fn (Staff $s) => strtolower($s->email))->all() : [];

        return array_values(array_diff($extras, $left));
    }

    /**
     * Addresses for an email that is not about one person's request.
     *
     * @return list<string>
     */
    public static function recipients(string $kind, ?Staff $actor = null): array
    {
        $people = self::members(self::defaultGroup($kind))
            ->filter(fn (Staff $s) => ! ($actor && $s->is($actor)) && (! isset(Notify::TYPES[$kind]) || Notify::wants($s, $kind))
                && (! self::needsAccounts($kind) || Access::allows($s, 'accounts')));

        return self::unique($people->pluck('email')->all(), self::extrasNow($kind));
    }

    /** @return list<string> */
    private static function unique(array ...$lists): array
    {
        $all = array_unique(array_map(fn ($e) => strtolower(trim((string) $e)), array_merge(...$lists)));

        return array_values(array_filter($all, fn ($e) => filter_var($e, FILTER_VALIDATE_EMAIL)));
    }

    // ---- Sending ---------------------------------------------------------------------------------

    /** The email that goes with a bell notification, if an admin has switched it on. */
    public static function event(string $kind, string $title, ?string $body, ?string $url, ?Staff $actor): void
    {
        if (! isset(self::KINDS[$kind]) || ! self::enabled($kind)) {
            return;
        }
        self::queue(self::recipients($kind, $actor), $title, 'Hi', array_filter([$title.'.', $body]), $url);
    }

    /**
     * HR: someone sent leave, time off or a timesheet. The approvers each get their own email. Extra addresses get a
     * copy without the link, and $masked in place of $line: the kind of leave can be private.
     *
     * @param  list<int>  $approvers
     */
    public static function hrRequest(string $kind, array $me, array $approvers, string $title, string $line, string $masked): void
    {
        if (! self::enabled($kind)) {
            return;
        }
        $by = (int) $me['id'];
        $deciders = Staff::where('active', true)->whereIn('id', $approvers)->get();
        $people = match (self::defaultGroup($kind)) {
            'approver' => $deciders,
            'hr_admins' => self::members('hr_admins'),
            default => collect(),
        };
        $people = $people->filter(fn (Staff $s) => $s->id !== $by && Notify::wants($s, 'hr_request'));
        foreach ($people as $s) {
            self::queue([$s->email], $title, 'Hi '.$s->name, [$line, 'It is waiting for your approval.'], route('hr.approvals'), true);
        }
        $names = $deciders->pluck('name')->implode(' or ');
        self::queue(array_values(array_diff(self::extrasNow($kind), self::unique($people->pluck('email')->all()))), $title, 'Hi',
            [$masked, 'It is waiting for approval'.($names ? ' by '.$names : '').'.'], null);
    }

    /** HR: a request was approved or rejected. $copy is the sentence for the extra addresses. */
    public static function hrDecision(string $kind, Staff $to, string $title, array $lines, string $url, string $copy): void
    {
        if (! self::enabled($kind)) {
            return;
        }
        $own = self::defaultGroup($kind) === 'requester' && $to->active && Notify::wants($to, 'hr_decision');
        if ($own) {
            self::queue([$to->email], $title, 'Hi '.$to->name, $lines, $url, true);
        }
        self::queue(array_values(array_diff(self::extrasNow($kind), $own ? self::unique([$to->email]) : [])), $title.': '.$to->name, 'Hi', [$copy], null);
    }

    /** 8 AM run: one email listing the machines whose PMA expires within 7 days. Returns the number of people it went to. */
    public static function pmaExpiring(): int
    {
        $machines = Notify::pmaSoon();
        $to = self::enabled('pma_expiring') && $machines->isNotEmpty() ? self::recipients('pma_expiring') : [];
        if ($to) {
            $lines = $machines->map(fn ($m) => $m->unit_id.': expires '.Notify::pmaWhen($m).', '.$m->pma_expiry->format('D, j M Y').($m->pma_no ? ' (PMA no. '.$m->pma_no.')' : ''));
            $n = $machines->count();
            self::queue($to, 'PMA expiring within 7 days: '.$n.' '.str('machine')->plural($n), 'Hi', $lines->all(), route('service.pma'));
            self::flush();
        }

        return count($to);
    }

    /** A sample of one email, sent only to the admin who asks for it. */
    public static function test(string $kind, Staff $to): void
    {
        $name = self::KINDS[$kind][1];
        self::deliver([$to->email], 'Test: '.$name, self::body('Hi '.$to->name, ['This is a test of the "'.$name.'" email. '.self::KINDS[$kind][2]], route('settings.emails')));
    }

    /** @param list<string> $to */
    private static function queue(array $to, string $subject, string $hi, array $lines, ?string $url, bool $hr = false): void
    {
        $to = self::unique($to);
        if (! $to) {
            return;
        }
        self::$outbox[] = [$to, $subject, self::body($hi, $lines, $url, $hr)];
        if (self::$hookedApp === spl_object_id(app())) {
            return;
        }
        self::$hookedApp = spl_object_id(app());
        app()->terminating(function () {
            self::$hookedApp = null;
            self::flush();
        });
    }

    public static function body(string $hi, array $lines, ?string $url, bool $hr = false): string
    {
        return $hi.",\n\n".implode("\n", $lines)."\n".($url ? "\nOpen ".($hr ? 'HR' : 'Rental Track').": $url\n" : '');
    }

    /** Web pages: runs after the page is sent. A failed email never stops the work it is about. */
    public static function flush(): void
    {
        $box = self::$outbox;
        self::$outbox = [];
        foreach ($box as [$to, $subject, $body]) {
            try {
                self::deliver($to, $subject, $body);
            } catch (\Throwable $e) {
                Log::error('Email "'.$subject.'" failed: '.$e->getMessage());
            }
        }
    }

    private static function deliver(array $to, string $subject, string $body): void
    {
        Mail::raw($body, fn ($m) => $m->to($to)->subject(trim(preg_replace('/\s+/', ' ', $subject))));
    }

    /** Someone's email changed: the emails they were added to follow them to the new address. */
    public static function replaceAddress(string $old, string $new, string $by): void
    {
        foreach (array_keys(self::KINDS) as $kind) {
            $list = Settings::emails(Settings::get(self::key($kind, 'to')));
            if (in_array(strtolower($old), $list, true)) {
                Settings::set(self::key($kind, 'to'), implode('; ', array_unique(array_map(fn ($e) => $e === strtolower($old) ? $new : $e, $list))), $by);
            }
        }
    }
}
