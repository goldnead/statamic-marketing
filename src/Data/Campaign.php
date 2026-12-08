<?php

namespace Goldnead\Marketing\Data;

use Carbon\CarbonImmutable;
use Goldnead\Marketing\Contracts\MailClass;
use Goldnead\Marketing\Services\PublicIssues;

/**
 * A campaign (broadcast) definition. Content is Antlers-enabled HTML that is
 * rendered per recipient and wrapped in the referenced template layout.
 *
 * Lifecycle: draft -> scheduled -> sending -> sent. Two states live beside
 * that path rather than on it: `series` for a template that never sends
 * itself (SeriesSync clones a child per term from it), and
 * `awaiting_approval` for such a child before an editor releases it.
 */
class Campaign
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    /** A template campaign: never sent, only cloned from. See SeriesSync. */
    public const STATUS_SERIES = 'series';

    /** A series child waiting for an editor's approval to go out. */
    public const STATUS_AWAITING_APPROVAL = 'awaiting_approval';

    public function __construct(
        public string $handle,
        public string $name,
        public string $subject = '',
        /**
         * The subject line variant B receives. `null` (or empty) means this
         * campaign is not an A/B test and everybody gets `$subject` — the
         * whole feature is opt-in through this one field.
         */
        public ?string $variantSubject = null,
        public ?string $preheader = null,
        public ?string $fromName = null,
        public ?string $fromEmail = null,
        public ?string $replyTo = null,
        public ?string $listHandle = null,
        public ?string $segmentHandle = null,
        public ?string $templateHandle = null,
        public string $content = '',
        public string $status = self::STATUS_DRAFT,
        public ?CarbonImmutable $scheduledAt = null,
        public ?CarbonImmutable $sentAt = null,
        /**
         * Has an editor released this campaign to the public web archive?
         *
         * `false` is the default and stays the default for every campaign that
         * already exists. A campaign is written for the people who asked for
         * it, and some of them carry prices, a segment's context or an
         * individual address — publishing that to the open web because a
         * package was updated is not a decision an addon may take on someone's
         * behalf. Releasing it is one deliberate act per campaign.
         */
        public bool $inArchive = false,
        /**
         * Which {@see MailClass} this campaign is sent under. `marketing` is
         * the default and the conservative one: a campaign nobody classified
         * is subject to the frequency cap rather than exempt from it. A
         * community digest or an event reminder is opted out by naming its
         * class, never by leaving the field alone.
         */
        public string $mailClass = MailClass::Marketing->value,
        /**
         * The share of the audience an A/B test runs on, in percent.
         *
         * `0` means that with a variant subject the whole audience is split
         * half and half. `10`–`50` is the test share of a winner send: the
         * test group gets both subjects, the rest gets the winner later. See
         * the AbTest service and README, "A/B test share".
         */
        public int $abShare = 0,
        /**
         * The handle of the template this campaign was cloned from, on a
         * child of the concert-mail series. Null on every ordinary campaign.
         *
         * @see SeriesSync
         */
        public ?string $series = null,
        /**
         * What term this child belongs to (`occurrence:<uuid>`), the key the
         * idempotent sync finds its own rows by. Null on every ordinary
         * campaign.
         */
        public ?string $sourceKey = null,
        /**
         * The term snapshot a series child renders through `{{ event:… }}`
         * (`meta['event']`), and on the template the series settings
         * (`meta['series']`: radius, days before, send time). Empty on every
         * ordinary campaign.
         *
         * @var array<string, mixed>
         */
        public array $meta = [],
        /**
         * "Ausgabe #N" of a weekly issue; null on every other campaign
         * (announcements, follow-ups, segment mails). The one marker that
         * makes a sent campaign eligible for the public issue pages, see
         * {@see PublicIssues}.
         */
        public ?int $issueNumber = null,
    ) {}

    /** Is a test share set that the winner send acts on? */
    public function hasTestShare(): bool
    {
        return $this->hasVariants() && $this->abShare > 0;
    }

    /** The classification the send path acts on. */
    public function mailClass(): MailClass
    {
        return MailClass::fromValue($this->mailClass);
    }

    /**
     * Is there a public web version of this campaign right now?
     *
     * Two conditions, and the second one is not decoration. The flag says an
     * editor wants this campaign public; the status says it has actually gone
     * out. A draft that is already flagged would otherwise be readable on the
     * open web before its own recipients have it, which is the one ordering
     * mistake a newsletter archive can make that cannot be taken back.
     */
    public function isArchived(): bool
    {
        return $this->inArchive && $this->status === self::STATUS_SENT;
    }

    /**
     * Is this campaign running an A/B test?
     *
     * One question, asked in one place, so "what counts as a test" cannot drift
     * between the job that assigns variants and the renderer that acts on them.
     * An empty string is not a variant: a form that posts a blank field must not
     * silently turn a normal campaign into a split test.
     */
    public function hasVariants(): bool
    {
        return $this->variantSubject !== null && trim($this->variantSubject) !== '';
    }

    /**
     * Does this campaign go out to people who are inside a running sequence too?
     *
     * Off unless an editor switched it on ("send anyway"). By default a
     * newsletter leaves out the people who are inside an automation that
     * pauses it ("one track at a time"); see StartCampaignJob.
     */
    public function sendsDuringSequences(): bool
    {
        return (bool) ($this->meta['send_during_sequences'] ?? false);
    }

    /**
     * How many people the send left out because they were inside a sequence.
     *
     * Null when the question was never asked (automations not installed, the
     * override on, a mail that is not a newsletter, or the campaign is not sent
     * yet); zero when it was asked and nobody was inside. The report shows the
     * tile for both numbers and hides it for null.
     */
    public function sequencePauseSkipped(): ?int
    {
        $skipped = $this->meta['sequence_pause']['skipped'] ?? null;

        return $skipped === null ? null : (int) $skipped;
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isSeries(): bool
    {
        return $this->status === self::STATUS_SERIES;
    }

    public function isScheduled(): bool
    {
        return $this->status === self::STATUS_SCHEDULED;
    }

    public function isSendable(): bool
    {
        return in_array($this->status, [self::STATUS_DRAFT, self::STATUS_SCHEDULED], true);
    }

    public function isEditable(): bool
    {
        // A series template is edited like any campaign but never sent, so it
        // is editable without being sendable. A waiting series child is too:
        // looking at it before the release is the moment somebody notices
        // the sentence they want to change. Its list and segment stay locked
        // (CampaignController::update), and the sync leaves its text alone.
        return $this->isSendable() || $this->isSeries() || $this->status === self::STATUS_AWAITING_APPROVAL;
    }

    public static function fromArray(array $data): self
    {
        return new self(
            handle: (string) $data['handle'],
            name: (string) ($data['name'] ?? $data['handle']),
            subject: (string) ($data['subject'] ?? ''),
            variantSubject: $data['variant_subject'] ?? null,
            preheader: $data['preheader'] ?? null,
            fromName: $data['from_name'] ?? null,
            fromEmail: $data['from_email'] ?? null,
            replyTo: $data['reply_to'] ?? null,
            listHandle: $data['list'] ?? null,
            segmentHandle: $data['segment'] ?? null,
            templateHandle: $data['template'] ?? null,
            content: (string) ($data['content'] ?? ''),
            status: (string) ($data['status'] ?? self::STATUS_DRAFT),
            scheduledAt: isset($data['scheduled_at']) && $data['scheduled_at']
                ? CarbonImmutable::parse($data['scheduled_at'])
                : null,
            sentAt: isset($data['sent_at']) && $data['sent_at']
                ? CarbonImmutable::parse($data['sent_at'])
                : null,
            // Absent means not archived. A YAML file written before this
            // release has no key here, and reading that silence as "publish
            // it" would put every past campaign on the open web the moment the
            // package is updated.
            inArchive: (bool) ($data['archive'] ?? false),
            mailClass: MailClass::fromValue($data['mail_class'] ?? null)->value,
            abShare: (int) ($data['ab_share'] ?? 0),
            series: $data['series'] ?? null,
            sourceKey: $data['source_key'] ?? null,
            meta: (array) ($data['meta'] ?? []),
            issueNumber: isset($data['issue_number']) && $data['issue_number'] !== '' ? (int) $data['issue_number'] : null,
        );
    }

    public function toArray(): array
    {
        return [
            'handle' => $this->handle,
            'name' => $this->name,
            'subject' => $this->subject,
            'variant_subject' => $this->variantSubject,
            'preheader' => $this->preheader,
            'from_name' => $this->fromName,
            'from_email' => $this->fromEmail,
            'reply_to' => $this->replyTo,
            'list' => $this->listHandle,
            'segment' => $this->segmentHandle,
            'template' => $this->templateHandle,
            'content' => $this->content,
            'status' => $this->status,
            'scheduled_at' => $this->scheduledAt?->toIso8601String(),
            'sent_at' => $this->sentAt?->toIso8601String(),
            'archive' => $this->inArchive,
            'mail_class' => $this->mailClass,
            'ab_share' => $this->abShare,
            'series' => $this->series,
            'source_key' => $this->sourceKey,
            'meta' => $this->meta,
            'issue_number' => $this->issueNumber,
        ];
    }
}
