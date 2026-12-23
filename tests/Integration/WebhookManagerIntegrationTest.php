<?php

use Goldnead\Marketing\Contracts\Repositories\MailingListRepository;
use Goldnead\Marketing\Data\MailingList;
use Goldnead\Marketing\Events\MessageBounced;
use Goldnead\Marketing\Events\MessageComplained;
use Goldnead\Marketing\Integrations\WebhookManager\ProcessEspEventHandler;
use Goldnead\Marketing\Models\Message;
use Goldnead\Marketing\Models\Subscription;
use Goldnead\Marketing\Services\SubscriptionService;
use Goldnead\WebhookManager\Events\TriggerDetected;
use Goldnead\WebhookManager\Facades\WebhookManager;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;

beforeEach(function (): void {
    if (! class_exists(WebhookManager::class)) {
        $this->markTestSkipped('goldnead/statamic-webhook-manager is not installed (run scripts/test-siblings.sh).');
    }
});

it('registers the marketing events as webhook-manager triggers', function (): void {
    foreach ([
        'marketing.subscriber.subscribed',
        'marketing.subscriber.pending',
        'marketing.subscriber.unsubscribed',
        'marketing.campaign.sent',
        'marketing.message.bounced',
        'marketing.message.complained',
    ] as $handle) {
        expect(WebhookManager::triggers()->get($handle))->not->toBeNull();
    }
});

it('registers the ESP inbound action handler', function (): void {
    $handler = WebhookManager::inboundActionHandlers()->get('marketing.process_esp_event');

    expect($handler)->not->toBeNull()
        ->and($handler)->toBeInstanceOf(ProcessEspEventHandler::class);
});

it('fires nothing for a list kept for somebody else, whose addresses and mails are not ours to pass on', function (): void {
    Event::fake([TriggerDetected::class]);

    foreach (['own' => false, 'choir_7' => true] as $handle => $separate) {
        app(MailingListRepository::class)->save(new MailingList(handle: $handle, name: $handle, doubleOptIn: false, separate: $separate));
        $subscription = Subscription::create(['list_handle' => $handle, 'email' => 'fan@example.com', 'status' => Subscription::STATUS_SUBSCRIBED]);
        $message = Message::create(['campaign_handle' => 'mail', 'subscription_id' => $subscription->id, 'email' => 'fan@example.com']);

        event(new MessageBounced($message));
        event(new MessageComplained($message));

        Event::assertDispatchedTimes(TriggerDetected::class, 2);
    }
});

it('re-emits a subscription as the webhook-manager TriggerDetected event', function (): void {
    Mail::fake();
    Event::fake([TriggerDetected::class]);

    app(MailingListRepository::class)->save(new MailingList(handle: 'newsletter', name: 'Newsletter', doubleOptIn: false));

    app(SubscriptionService::class)->subscribe(
        app(MailingListRepository::class)->find('newsletter'),
        'hook@example.com',
    );

    Event::assertDispatched(
        TriggerDetected::class,
        function ($event) {
            return $event->trigger->triggerHandle === 'marketing.subscriber.subscribed'
                && ($event->trigger->payload['email'] ?? null) === 'hook@example.com';
        },
    );
});
