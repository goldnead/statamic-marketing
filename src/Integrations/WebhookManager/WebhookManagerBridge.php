<?php

namespace Goldnead\Marketing\Integrations\WebhookManager;

use Goldnead\Marketing\Events\CampaignSent;
use Goldnead\Marketing\Events\MarketingSubscribed;
use Goldnead\Marketing\Events\MarketingUnsubscribed;
use Goldnead\Marketing\Events\MessageBounced;
use Goldnead\Marketing\Events\MessageComplained;
use Goldnead\Marketing\Events\MessageEventBase;
use Goldnead\Marketing\Events\SubscriptionPending;
use Goldnead\WebhookManager\Events\TriggerDetected;
use Goldnead\WebhookManager\Facades\WebhookManager;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Log;

/**
 * Optional integration with goldnead/statamic-webhook-manager.
 *
 * When that addon is installed this bridge (a) registers the marketing
 * lifecycle events as webhook-manager triggers so they can fire outbound
 * webhooks, and (b) registers the ESP-feedback inbound action so bounce and
 * complaint webhooks from Mailgun/Postmark/… can be mapped straight onto
 * subscriptions. No-op when the addon is absent — nothing here touches its
 * classes before the class_exists() guard passes.
 */
class WebhookManagerBridge
{
    /**
     * Marketing event class => [trigger handle, lang key of the CP label].
     *
     * @var array<class-string, array{0: string, 1: string}>
     */
    public const TRIGGERS = [
        MarketingSubscribed::class => ['marketing.subscriber.subscribed', 'marketing::webhooks.subscriber_subscribed'],
        SubscriptionPending::class => ['marketing.subscriber.pending', 'marketing::webhooks.subscriber_pending'],
        MarketingUnsubscribed::class => ['marketing.subscriber.unsubscribed', 'marketing::webhooks.subscriber_unsubscribed'],
        CampaignSent::class => ['marketing.campaign.sent', 'marketing::webhooks.campaign_sent'],
        MessageBounced::class => ['marketing.message.bounced', 'marketing::webhooks.message_bounced'],
        MessageComplained::class => ['marketing.message.complained', 'marketing::webhooks.message_complained'],
    ];

    protected bool $booted = false;

    public static function available(): bool
    {
        return (bool) config('marketing.integrations.webhook_manager', true)
            && class_exists(WebhookManager::class);
    }

    public function boot(Dispatcher $events): void
    {
        if ($this->booted || ! static::available()) {
            return;
        }

        // The binding appears once the sibling's provider booted; bail without
        // marking booted so a later attempt can still succeed.
        if (! app()->bound('webhook-manager')) {
            return;
        }

        $this->booted = true;

        foreach (static::TRIGGERS as $eventClass => [$handle, $label]) {
            try {
                WebhookManager::registerTrigger(
                    new MarketingTrigger($handle, $label)
                );
            } catch (\Throwable $e) {
                Log::warning('Marketing → Webhook Manager bridge could not register trigger ['.$handle.']: '.$e->getMessage());

                continue;
            }

            $events->listen($eventClass, function ($event) use ($handle): void {
                $this->dispatch($handle, $event);
            });
        }

        try {
            WebhookManager::registerInboundActionHandler(
                app(ProcessEspEventHandler::class)
            );
        } catch (\Throwable $e) {
            Log::warning('Marketing → Webhook Manager bridge could not register the ESP inbound action: '.$e->getMessage());
        }
    }

    /** Fail-safe: a webhook-manager error must never break the marketing pipeline. */
    protected function dispatch(string $handle, object $event): void
    {
        try {
            // A bounce on a list kept for somebody else carries an address
            // that is not ours to pass on.
            if ($event instanceof MessageEventBase && $event->message->subscription?->onSeparateList()) {
                return;
            }

            $trigger = WebhookManager::triggers()->get($handle);

            if (! $trigger) {
                return;
            }

            event(new TriggerDetected(
                $trigger->build($event)
            ));
        } catch (\Throwable $e) {
            Log::warning('Marketing → Webhook Manager bridge failed for ['.$handle.']: '.$e->getMessage());
        }
    }
}
