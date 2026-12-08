<?php

use Carbon\CarbonImmutable;
use Goldnead\Marketing\Contracts\Repositories\CampaignRepository;
use Goldnead\Marketing\Contracts\Repositories\MailingListRepository;
use Goldnead\Marketing\Data\Campaign;
use Goldnead\Marketing\Data\MailingList;
use Goldnead\Marketing\Services\PublicIssues;

/**
 * Weekly issues on the public web, a few days after they went out.
 *
 * What a site must be able to rely on, in the order it would be hurt by it:
 * nothing unsent, nothing too early, no announcement, nothing personal.
 */
beforeEach(function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-08 12:00:00'));

    config()->set('marketing.issues.public_after_days', 3);

    app(MailingListRepository::class)->save(new MailingList(
        handle: 'newsletter',
        name: 'Newsletter',
        doubleOptIn: false,
    ));

    $this->saveCampaign = function (array $overrides = []): Campaign {
        $campaign = new Campaign(
            handle: $overrides['handle'] ?? 'twang_24_11',
            name: $overrides['name'] ?? 'Twang',
            subject: $overrides['subject'] ?? 'Twang muss nicht nach Ente klingen',
            preheader: $overrides['preheader'] ?? 'Kurz und knapp',
            listHandle: 'newsletter',
            content: $overrides['content'] ?? '<p>Hey{{ if first_name }} {{ first_name | ucfirst }}{{ /if }},</p><p>Lies <a href="https://example.com/x">das hier</a>.</p>',
            status: $overrides['status'] ?? Campaign::STATUS_SENT,
            sentAt: array_key_exists('sentAt', $overrides) ? $overrides['sentAt'] : CarbonImmutable::parse('2026-12-04 06:00:00'),
            issueNumber: array_key_exists('issueNumber', $overrides) ? $overrides['issueNumber'] : 25,
        );

        app(CampaignRepository::class)->save($campaign);

        return $campaign;
    };
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
});

it('shows a sent weekly issue older than three days', function (): void {
    ($this->saveCampaign)();

    $issues = app(PublicIssues::class);

    expect($issues->all())->toHaveCount(1);

    $issue = $issues->find('ausgabe-25-twang-muss-nicht-nach-ente-klingen');

    expect($issue)->not->toBeNull()
        ->and($issue->number)->toBe(25)
        ->and($issue->title)->toBe('Twang muss nicht nach Ente klingen')
        ->and($issue->excerpt)->toBe('Kurz und knapp')
        ->and($issue->html)->toContain('das hier')
        ->and($issue->sentAt->toDateString())->toBe('2026-12-04');
});

it('holds an issue back until three full days have passed', function (): void {
    ($this->saveCampaign)(['sentAt' => CarbonImmutable::parse('2026-12-06 06:00:00')]);

    expect(app(PublicIssues::class)->all())->toBeEmpty()
        ->and(app(PublicIssues::class)->find('ausgabe-25-twang-muss-nicht-nach-ente-klingen'))->toBeNull();

    // Exactly on the boundary the issue is released, a minute before it is not.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09 05:59:00'));
    expect(app(PublicIssues::class)->all())->toBeEmpty();

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-09 06:00:00'));
    expect(app(PublicIssues::class)->all())->toHaveCount(1);
});

it('never shows an announcement, which carries no issue number', function (): void {
    ($this->saveCampaign)(['handle' => 'labor_ankuendigung', 'subject' => 'Mein Arrangier-Labor', 'issueNumber' => null, 'sentAt' => CarbonImmutable::parse('2026-11-23 12:00:00')]);

    expect(app(PublicIssues::class)->all())->toBeEmpty()
        ->and(app(PublicIssues::class)->find('ausgabe-25-mein-arrangier-labor'))->toBeNull();
});

it('never shows a draft, a scheduled or a sending campaign, whatever its issue number says', function (string $status): void {
    ($this->saveCampaign)(['status' => $status, 'sentAt' => null]);

    expect(app(PublicIssues::class)->all())->toBeEmpty();
})->with([
    Campaign::STATUS_DRAFT,
    Campaign::STATUS_SCHEDULED,
    Campaign::STATUS_SENDING,
]);

it('shows nothing at all while the site has not switched the feature on', function (): void {
    config()->set('marketing.issues.public_after_days', null);

    ($this->saveCampaign)();

    expect(app(PublicIssues::class)->all())->toBeEmpty();
});

it('lists the newest issue first', function (): void {
    ($this->saveCampaign)(['handle' => 'a', 'subject' => 'Erste', 'issueNumber' => 20, 'sentAt' => CarbonImmutable::parse('2026-10-17 06:00:00')]);
    ($this->saveCampaign)(['handle' => 'c', 'subject' => 'Dritte', 'issueNumber' => 26, 'sentAt' => CarbonImmutable::parse('2026-12-01 06:00:00')]);
    ($this->saveCampaign)(['handle' => 'b', 'subject' => 'Zweite', 'issueNumber' => 25, 'sentAt' => CarbonImmutable::parse('2026-11-24 06:00:00')]);

    expect(app(PublicIssues::class)->all()->pluck('number')->all())->toBe([26, 25, 20]);
});

it('carries nothing personal into the public html', function (): void {
    ($this->saveCampaign)([
        'content' => '<p>Hey{{ if first_name }} {{ first_name | ucfirst }}{{ /if }}, {{ email }}|{{ name }}|</p>'
            .'<p><a href="{{ unsubscribe_url }}">Abmelden</a> · <a href="{{ preferences_url }}">Einstellungen</a> · <a href="{{ web_url }}">Im Browser</a></p>'
            .'<p><a href="https://example.com/x">Ein Link</a></p>'
            .'<img src="https://example.com/!/marketing/o/abc.gif" width="1" height="1" alt="">'
            .'<img src="https://example.com/pixel.gif" width="1" height="1" alt="">'
            .'<img src="https://example.com/hero.png" width="574" alt="Ausgabe #25">'
            .'<script>alert(1)</script><p onclick="x()">Text</p>',
    ]);

    $html = app(PublicIssues::class)->find('ausgabe-25-twang-muss-nicht-nach-ente-klingen')->html;

    expect($html)
        ->not->toContain('{{')
        ->not->toContain('unsubscribe')
        ->not->toContain('Abmelden')
        ->not->toContain('Einstellungen')
        ->not->toContain('Im Browser')
        ->not->toContain('/!/marketing/')
        ->not->toContain('pixel.gif')
        ->not->toContain('<script')
        ->not->toContain('onclick')
        ->toContain('href="https://example.com/x"')
        ->toContain('hero.png');
});

it('resolves the greeting to the neutral word instead of a stranger or a gap', function (): void {
    config()->set('marketing.archive.neutral_name', 'Leser:in');

    ($this->saveCampaign)();

    expect(app(PublicIssues::class)->all()->first()->html)->toContain('Hey Leser:in,');
});

it('round-trips the issue number through the storage driver', function (): void {
    ($this->saveCampaign)(['issueNumber' => 27]);

    expect(app(CampaignRepository::class)->find('twang_24_11')->issueNumber)->toBe(27);

    ($this->saveCampaign)(['issueNumber' => null]);

    expect(app(CampaignRepository::class)->find('twang_24_11')->issueNumber)->toBeNull();
});

it('does not touch the existing web archive flag', function (): void {
    ($this->saveCampaign)();

    // Released as an issue is not released through the per-campaign switch:
    // the two stay independent, an issue is not "archived" by being public.
    expect(app(CampaignRepository::class)->find('twang_24_11')->isArchived())->toBeFalse();
});
