<?php

namespace App\Services\Prints;

use RuntimeException;
use Stripe\StripeClient;

/**
 * The two Stripe Checkout calls the print store makes (Eugene fork). Behind a class so tests can swap it.
 * Uses PRINTS_STRIPE_SECRET (falls back to STRIPE_SECRET). Refuses a live key while Prodigi is in sandbox,
 * so a test setup can never take real money for orders the lab will never print.
 */
class StripeCheckoutGateway
{
    protected function client(): StripeClient
    {
        $secret = (string) config('fork.prints.stripe_secret');

        if ($secret === '') {
            throw new RuntimeException('Stripe key for prints is not set (PRINTS_STRIPE_SECRET / STRIPE_SECRET).');
        }

        if (str_starts_with($secret, 'sk_live') && app(ProdigiClient::class)->env() !== 'live') {
            throw new RuntimeException('Refusing a live Stripe key while Prodigi is in sandbox mode.');
        }

        return new StripeClient($secret);
    }

    /** @return array{id: string, url: string} */
    public function createSession(array $params): array
    {
        $session = $this->client()->checkout->sessions->create($params);

        return ['id' => $session->id, 'url' => $session->url];
    }

    /** Refund a payment in full; returns the refund id. */
    public function refund(string $paymentIntent): string
    {
        return $this->client()->refunds->create(['payment_intent' => $paymentIntent])->id;
    }

    /** A Stripe customer (used for add-on orders, so tax uses the original shipping address). */
    public function createCustomer(array $params): string
    {
        return $this->client()->customers->create($params)->id;
    }

    /**
     * When Stripe releases a payment to the bank (its balance transaction's available_on).
     * Null when Stripe hasn't said yet.
     */
    public function fundsAvailableAt(string $paymentIntent): ?\Illuminate\Support\Carbon
    {
        $intent = $this->client()->paymentIntents->retrieve($paymentIntent, ['expand' => ['latest_charge.balance_transaction']]);
        $available = $intent->latest_charge->balance_transaction->available_on ?? null;

        return $available ? \Illuminate\Support\Carbon::createFromTimestamp($available) : null;
    }

    /** @return array<string, mixed> */
    public function retrieveSession(string $id): array
    {
        return $this->client()->checkout->sessions->retrieve($id)->toArray();
    }
}
