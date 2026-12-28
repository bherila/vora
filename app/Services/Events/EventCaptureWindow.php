<?php

namespace App\Services\Events;

use App\Models\Event;
use App\Models\User;
use App\Support\CaptureTime;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * The per-Event capture-time rule (docs/event-instances.md, "Only photos taken
 * during the Event"). An Event with both a start and an end may refuse uploads
 * whose capture time falls outside that span, widened by a margin of hours.
 *
 * Capture times are reported by the browser and so untrusted: a file without
 * one is always accepted, which means anyone can bypass the rule by stripping
 * EXIF. It catches honest mistakes, not adversaries. Organizers (admins and
 * the Event's hosts) are exempt, as is the operator's `events:import-photos` command.
 * Only adding media to an Event is checked: what is already there stays,
 * whatever later changes to the Event's dates or margin.
 */
final class EventCaptureWindow
{
    public const MAX_HOURS = 48;

    /** The margin the Event form suggests when the rule is turned on. */
    public const DEFAULT_HOURS = 3;

    /** The machine-readable reason a refused upload's response carries. */
    public const CODE = 'outside_capture_window';

    public function __construct(private readonly EventAccess $access) {}

    /**
     * The accepted span, margin included, or null when the rule is off.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    public function window(Event $event): ?array
    {
        $hours = $event->capture_window_hours;
        if ($hours === null || $event->starts_at === null || $event->ends_at === null) {
            return null;
        }

        return [$event->starts_at->utc()->subHours($hours), $event->ends_at->utc()->addHours($hours)];
    }

    /** Whether the rule checks this uploader's files: on, and not one of its organizers. */
    public function appliesTo(Event $event, User $uploader): bool
    {
        return $this->window($event) !== null && ! $this->access->canManage($uploader, $event);
    }

    /** Whether a file taken at $capturedAt is refused. A file with no capture time never is. */
    public function refuses(Event $event, User $uploader, ?CarbonInterface $capturedAt): bool
    {
        if ($capturedAt === null || ! $this->appliesTo($event, $uploader)) {
            return false;
        }
        [$from, $to] = $this->window($event) ?? throw new \LogicException('Missing window.');

        return $capturedAt->lt($from) || $capturedAt->gt($to);
    }

    /** Why the file is refused, or null when it is accepted. */
    public function refusal(Event $event, User $uploader, ?CarbonInterface $capturedAt): ?string
    {
        return $capturedAt !== null && $this->refuses($event, $uploader, $capturedAt) ? $this->message($event, $capturedAt) : null;
    }

    /**
     * The same for a time as the browser reported it: one without an offset
     * is read in the Event's time zone, as Submit stores it.
     */
    public function refusalForReported(Event $event, User $uploader, ?string $reportedCapturedAt): ?string
    {
        return $this->appliesTo($event, $uploader)
            ? $this->refusal($event, $uploader, CaptureTime::parse($reportedCapturedAt, $event->timezone)) : null;
    }

    /** Refuse before anything is reserved or signed: 422 with the message and CODE. */
    public function assertAccepts(Event $event, User $uploader, ?CarbonInterface $capturedAt): void
    {
        $refusal = $this->refusal($event, $uploader, $capturedAt);
        if ($refusal !== null) {
            throw new HttpResponseException(response()->json(['success' => false, 'message' => $refusal, 'code' => self::CODE], 422));
        }
    }

    /**
     * What the viewer's uploads must fall within, or null when nothing is
     * checked for them (the rule is off, or they run the Event).
     *
     * @return array{from: string, to: string, hours: int, description: string}|null
     */
    public function forViewer(Event $event, User $viewer): ?array
    {
        if (! $this->appliesTo($event, $viewer)) {
            return null;
        }
        [$from, $to] = $this->window($event) ?? throw new \LogicException('Missing window.');

        return [
            'from' => $from->toIso8601String(), 'to' => $to->toIso8601String(),
            'hours' => (int) $event->capture_window_hours, 'description' => $this->describe($event, false),
        ];
    }

    /** "Taken Dec 12, 2026, outside this Event (Dec 18–19, 2026, with 3 hours either side)." */
    public function message(Event $event, CarbonInterface $capturedAt): string
    {
        [$from, $to] = $this->window($event) ?? throw new \LogicException('Missing window.');
        $zone = $event->timezone;
        $taken = CarbonImmutable::instance($capturedAt)->setTimezone($zone);
        // A date alone reads as inside the Event when the photo was taken on
        // one of its days (or a margin's): name the times then.
        $day = $taken->format('Y-m-d');
        $withTimes = $day >= $from->setTimezone($zone)->format('Y-m-d') && $day <= $to->setTimezone($zone)->format('Y-m-d');

        return __('Taken :date, outside this Event (:window).', ['date' => $this->moment($taken, $withTimes), 'window' => $this->describe($event, $withTimes)]);
    }

    /** The Event's own span in its time zone, then the margin: "Dec 18–19, 2026, with 3 hours either side". */
    public function describe(Event $event, bool $withTimes): string
    {
        $zone = $event->timezone;
        $start = ($event->starts_at ?? throw new \LogicException('Missing start.'))->setTimezone($zone);
        $end = ($event->ends_at ?? throw new \LogicException('Missing end.'))->setTimezone($zone);
        if (! $withTimes && $start->isSameDay($end)) {
            $span = $this->moment($start, false);
        } elseif ($withTimes || app()->getLocale() !== 'en') {
            $span = $this->moment($start, $withTimes).' – '.$this->moment($end, $withTimes);
        } elseif ($start->isSameMonth($end)) {
            $span = $start->format('M j').'–'.$end->format('j, Y');
        } elseif ($start->isSameYear($end)) {
            $span = $start->format('M j').' – '.$end->format('M j, Y');
        } else {
            $span = $start->format('M j, Y').' – '.$end->format('M j, Y');
        }
        $hours = (int) $event->capture_window_hours;

        return $hours === 0 ? $span : trans_choice(':span, with :count hour either side|:span, with :count hours either side', $hours, ['span' => $span]);
    }

    /** "Dec 12, 2026", or "Dec 12, 2026, 6:30 PM", as the page's language writes it. */
    private function moment(CarbonImmutable $at, bool $withTime): string
    {
        return app()->getLocale() === 'en'
            ? $at->format($withTime ? 'M j, Y, g:i A' : 'M j, Y')
            : $at->locale(app()->getLocale())->isoFormat($withTime ? 'lll' : 'll');
    }
}
