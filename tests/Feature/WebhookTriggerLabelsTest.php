<?php

use Goldnead\Marketing\Integrations\WebhookManager\WebhookManagerBridge;

it('keeps every trigger handle as it is, receivers depend on them', function (): void {
    expect(array_column(array_values(WebhookManagerBridge::TRIGGERS), 0))->toBe([
        'marketing.subscriber.subscribed',
        'marketing.subscriber.pending',
        'marketing.subscriber.unsubscribed',
        'marketing.campaign.sent',
        'marketing.message.bounced',
        'marketing.message.complained',
    ]);
});

it('labels every trigger as "Marketing: moment" in both languages', function (string $locale): void {
    app()->setLocale($locale);

    foreach (WebhookManagerBridge::TRIGGERS as [$handle, $key]) {
        expect(app('translator')->hasForLocale($key, $locale))->toBeTrue()
            ->and(__($key))->toStartWith('Marketing: ');
    }
})->with(['de', 'en']);
