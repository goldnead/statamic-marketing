<?php

use Goldnead\BrandContext\Sending\SenderIdentity;
use Goldnead\Leadhub\Models\Contact;
use Goldnead\Leadhub\Models\Event;
use Goldnead\Marketing\Contracts\Repositories\CampaignRepository;
use Goldnead\Marketing\Contracts\Repositories\MailingListRepository;
use Goldnead\Marketing\Contracts\SenderIdentityResolver;
use Goldnead\Marketing\Data\Campaign;
use Goldnead\Marketing\Data\ListPreference;
use Goldnead\Marketing\Data\MailingList;
use Goldnead\Marketing\Mail\CampaignMail;
use Goldnead\Marketing\Mail\ConfirmSubscriptionMail;
use Goldnead\Marketing\Models\Message;
use Goldnead\Marketing\Models\Subscription;
use Goldnead\Marketing\Sending\SingleSend;
use Goldnead\Marketing\Services\CampaignRenderer;
use Goldnead\Marketing\Services\CampaignSender;
use Goldnead\Marketing\Services\EspEventProcessor;
use Goldnead\Marketing\Services\SubscriptionPreferences;
use Goldnead\Marketing\Services\SubscriptionService;
use Goldnead\Marketing\Support\TagLinks;
use Goldnead\Suppression\Reasons;
use Goldnead\Suppression\SuppressionService;
use Illuminate\Support\Facades\Mail;

/**
 * A list this installation keeps for somebody else: a platform whose customers send their own newsletters.
 *
 * Its subscribers are the customer's people. They never become contacts of the platform, the platform's own subscribers
 * never see the list, and an opt-out on one side says nothing about the other.
 */
beforeEach(function (): void {
    Mail::fake();

    $lists = app(MailingListRepository::class);
    $lists->save(new MailingList(handle: 'own', name: 'Our newsletter', doubleOptIn: false));
    $lists->save(new MailingList(handle: 'choir_7', name: 'Klangwerk', doubleOptIn: false, separate: true, fromName: 'Klangwerk e. V.'));

    $this->own = $lists->find('own');
    $this->choir = $lists->find('choir_7');
    $this->service = app(SubscriptionService::class);

    app(CampaignRepository::class)->save(new Campaign(
        handle: 'choir-mail',
        name: 'Choir mail',
        subject: 'Our concert',
        listHandle: 'choir_7',
        content: '<p>Come and listen.</p><p><a href="{{ unsubscribe_url }}">Unsubscribe</a></p>',
    ));
    $this->campaign = app(CampaignRepository::class)->find('choir-mail');
});

it('keeps both settings through the repository, in each driver', function (string $driver): void {
    config(['marketing.storage.driver' => $driver]);
    $lists = app(MailingListRepository::class);
    $lists->save(new MailingList(handle: 'choir_8', name: 'Ahornklang', separate: true, fromName: 'Ahornklang'));
    $lists->save(new MailingList(handle: 'plain', name: 'Plain'));

    expect($lists->find('choir_8')->separate)->toBeTrue()
        ->and($lists->find('choir_8')->fromName)->toBe('Ahornklang')
        ->and($lists->find('plain')->separate)->toBeFalse()
        ->and($lists->find('plain')->fromName)->toBeNull();
})->with(['flat', 'eloquent']);

it('makes no contact out of a subscriber, on the way in and on the way out', function (): void {
    $subscription = $this->service->subscribe($this->choir, 'fan@example.test');
    $this->service->unsubscribe($subscription);

    expect($subscription->fresh()->status)->toBe(Subscription::STATUS_UNSUBSCRIBED)
        ->and($subscription->fresh()->contact_uuid)->toBeNull()
        ->and(Contact::query()->count())->toBe(0);
});

it('writes nothing on a contact the installation already has under that address', function (): void {
    $this->service->subscribe($this->own, 'fan@example.test');
    $before = Event::query()->count();

    $subscription = $this->service->subscribe($this->choir, 'fan@example.test');
    app(CampaignSender::class)->queue($this->campaign);
    config(['marketing.unsubscribe.global_opt_out' => true]);
    $this->service->unsubscribe($subscription);

    expect(Event::query()->count())->toBe($before)
        ->and((bool) Contact::query()->sole()->do_not_contact)->toBeFalse();
});

it('keeps the tag of a tag link on the subscription, not on a contact', function (): void {
    $subscription = $this->service->subscribe($this->choir, 'fan@example.test');

    app(TagLinks::class)->apply($subscription, ['alto']);

    expect($subscription->fresh()->meta['tags'])->toBe(['alto'])
        ->and(Contact::query()->count())->toBe(0);
});

it('writes in the name of whoever the list belongs to, also where the brand has a sender of its own, and without our postal line', function (): void {
    config(['marketing.footer.postal_line' => 'Platform GmbH, Hauptstr. 1']);
    app()->instance(SenderIdentityResolver::class, new class implements SenderIdentityResolver
    {
        public function resolve(?int $brandId): SenderIdentity
        {
            return SenderIdentity::of(null, 'post@example.test', 'Platform');
        }
    });
    app(CampaignRepository::class)->save(new Campaign(handle: 'own-mail', name: 'Own', subject: 'News', listHandle: 'own', content: '<p>News.</p>'));
    $this->service->subscribe($this->choir, 'fan@example.test');
    $this->service->subscribe($this->own, 'reader@example.test');

    app(CampaignSender::class)->queue($this->campaign);
    app(CampaignSender::class)->queue(app(CampaignRepository::class)->find('own-mail'));

    Mail::assertSent(CampaignMail::class, fn (CampaignMail $mail) => $mail->hasTo('fan@example.test')
        && $mail->build()->hasFrom('post@example.test', 'Klangwerk e. V.') && ! str_contains($mail->rendered->html, 'Hauptstr') && $mail->viewData['postalLine'] === null);
    Mail::assertSent(CampaignMail::class, fn (CampaignMail $mail) => $mail->hasTo('reader@example.test')
        && $mail->build()->hasFrom('post@example.test', 'Platform') && str_contains($mail->rendered->html, 'Hauptstr'));
});

it('sends content that is a whole document as it is, and reads the text part from its body', function (): void {
    $this->campaign->content = '<!doctype html><html><head><title>Klangwerk</title><style>.a{color:red}</style></head><body><h1>Our concert</h1><p><a href="{{ unsubscribe_url }}">Unsubscribe</a></p></body></html>';
    $subscription = $this->service->subscribe($this->choir, 'fan@example.test');

    $mail = app(CampaignRenderer::class)->render($this->campaign, $this->choir, $subscription);

    expect(substr_count(strtolower($mail->html), '<html'))->toBe(1)
        ->and($mail->html)->toContain(route('marketing.unsubscribe', $subscription->token))
        ->and($mail->text)->toStartWith('Our concert')->not->toContain('color:red');
});

it('sends without asking for a contact', function (): void {
    $this->service->subscribe($this->choir, 'fan@example.test');

    app(CampaignSender::class)->queue($this->campaign);

    expect(Message::query()->sole()->status)->toBe(Message::STATUS_SENT);
    Mail::assertSent(CampaignMail::class, 1);
});

it('sends a single mail without asking for a contact', function (): void {
    $subscription = $this->service->subscribe($this->choir, 'fan@example.test');

    expect(app(SingleSend::class)->send($this->campaign, $this->choir, $subscription)->wasSent())->toBeTrue();
});

it('is not stopped by an opt-out towards the installation, and still by the suppression list', function (): void {
    $this->service->subscribe($this->own, 'fan@example.test');
    Contact::query()->update(['do_not_contact' => true]);
    $this->service->subscribe($this->choir, 'fan@example.test');
    $this->service->subscribe($this->choir, 'objector@example.test');
    app(SuppressionService::class)->suppress('objector@example.test', Reasons::COMPLAINT);

    app(CampaignSender::class)->queue($this->campaign);

    Mail::assertSent(CampaignMail::class, 1);
    Mail::assertSent(CampaignMail::class, fn (CampaignMail $mail) => $mail->hasTo('fan@example.test'));
});

it('does not opt a contact out when a mail of the separate list bounces', function (): void {
    $this->service->subscribe($this->own, 'fan@example.test');
    $this->service->subscribe($this->choir, 'fan@example.test');
    app(CampaignSender::class)->queue($this->campaign);
    $events = Event::query()->count();

    app(EspEventProcessor::class)->process(['event' => 'complained', 'message_uuid' => Message::query()->sole()->uuid]);

    expect(Event::query()->count())->toBe($events);
});

it('stays out of the preferences of everybody else, and shows nothing but itself to its own subscribers', function (): void {
    $own = $this->service->subscribe($this->own, 'fan@example.test');
    $choir = $this->service->subscribe($this->choir, 'fan@example.test');
    $handles = fn (Subscription $s) => app(SubscriptionPreferences::class)->forSubscription($s)->rows->map(fn (ListPreference $row) => $row->handle())->all();

    expect($handles($own))->toBe(['own'])
        ->and($handles($choir))->toBe(['choir_7']);
});

it('links to its own unsubscribe page, also with a preference centre installed', function (): void {
    marketingFakePreferenceCenterClass();
    marketingFakePreferenceCenterRoute();
    $choir = $this->service->subscribe($this->choir, 'fan@example.test');
    $own = $this->service->subscribe($this->own, 'fan@example.test');
    $renderer = app(CampaignRenderer::class);

    expect($renderer->variables($this->campaign, $this->choir, $choir)['unsubscribe_url'])->toBe(route('marketing.unsubscribe', $choir->token))
        ->and($renderer->variables($this->campaign, $this->own, $own)['unsubscribe_url'])->not->toBe(route('marketing.unsubscribe', $own->token));

    $this->service->unsubscribe($choir);
    $this->get(route('marketing.unsubscribe', $choir->token))->assertOk()->assertViewHas('preferencesUrl', null);
});

it('asks for the confirmation under the name of whoever the list belongs to', function (): void {
    config(['marketing.from.email' => 'post@example.test', 'marketing.from.name' => 'Platform']);
    $lists = app(MailingListRepository::class);
    $lists->save(new MailingList(handle: 'choir_9', name: 'Klangwerk', doubleOptIn: true, separate: true, fromName: 'Klangwerk e. V.'));
    $lists->save(new MailingList(handle: 'own_double', name: 'Ours', doubleOptIn: true));

    $this->service->subscribe($lists->find('choir_9'), 'fan@example.test');
    $this->service->subscribe($lists->find('own_double'), 'reader@example.test');

    // The fake never builds the mail, and the sender is decided in build().
    Mail::assertSent(ConfirmSubscriptionMail::class, fn (ConfirmSubscriptionMail $mail) => $mail->hasTo('fan@example.test') && $mail->build()->hasFrom('post@example.test', 'Klangwerk e. V.'));
    Mail::assertSent(ConfirmSubscriptionMail::class, fn (ConfirmSubscriptionMail $mail) => $mail->hasTo('reader@example.test') && $mail->build()->hasFrom('post@example.test', 'Platform'));
});
