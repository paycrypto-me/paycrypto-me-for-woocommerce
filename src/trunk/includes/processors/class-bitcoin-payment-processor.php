<?php
/**
 * PayCrypto.Me Gateway for WooCommerce
 *
 * @package     WooCommerce\PayCryptoMe
 * @class       BitcoinPaymentProcessor
 * @extends     PaymentProcessor
 * @author      PayCrypto.Me
 * @copyright   2025 PayCrypto.Me
 * @license     GNU General Public License v3.0
 */

namespace PayCryptoMe\WooCommerce;

use BitWasp\Bitcoin\Network\NetworkInterface;

\defined('ABSPATH') || exit;

class BitcoinPaymentProcessor extends AbstractPaymentProcessor
{
    /** Bound one checkout's consecutive reservations well below the BIP-44 gap limit of 20. */
    private const MAX_TERMINAL_DERIVATION_ATTEMPTS = 5;

    private BitcoinAddressService $bitcoin_address_service;
    private PayCryptoMeDBStatementsService $db;

    public function __construct(
        \WC_Payment_Gateway $gateway,
        ?BitcoinAddressService $bitcoin_address_service = null,
        ?PayCryptoMeDBStatementsService $db = null
    ) {
        parent::__construct($gateway);
        $this->bitcoin_address_service = $bitcoin_address_service ?? new BitcoinAddressService();
        $this->db = $db ?? new PayCryptoMeDBStatementsService();
    }

    public function process(\WC_Order $order, array $payment_data): array
    {
        $payment_data['payment_number_confirmations'] = (int) abs((int) $this->gateway->get_option('payment_number_confirmations', 0));
        $payment_data['crypto_network']               = (string) $this->gateway->get_option('selected_network', 'mainnet');

        $xPub = $this->gateway->get_option('network_identifier');
        // Same value that goes into the order meta and the wallet row, not a second read of the
        // option: read separately without the 'mainnet' default, an unset setting recorded the
        // order as mainnet while resolve_bitcoin_network() derived a testnet address for it.
        $network = $payment_data['crypto_network'];

        $bitcoin_network = $this->resolve_bitcoin_network($network);

        if (empty($xPub)) {
            throw new PayCryptoMeException('Bitcoin xPub is not configured in the payment gateway settings.');
        }

        // Accept either an extended public key (xpub/ypub/zpub/...) or a single
        // static Bitcoin address (bech32/legacy). If a static address is provided
        // treat it as the payment address for this order (no derivation).
        if ($this->bitcoin_address_service->validate_bitcoin_address($xPub, $bitcoin_network)) {
            $payment_address = $this->resolve_static_address($order, $xPub);

            $payment_data['payment_address'] = $payment_address;
            $payment_data['payment_uri']     = $this->build_payment_uri($order, $payment_address, $payment_data['crypto_amount']);

            return $this->finalize($payment_data, $order);
        }

        $xpub_logger = fn($message, $level) => $this->gateway->register_paycrypto_me_log($message, $level);

        if (!$this->bitcoin_address_service->validate_extended_pubkey($xPub, $bitcoin_network, $xpub_logger)) {
            throw new PayCryptoMeException(
                \sprintf(
                    'Invalid Bitcoin extended public key configured: %s. Supported formats are xpub, ypub, zpub, tpub, upub, and vpub.',
                    esc_html(substr($xPub, 0, 4) . '...' . substr($xPub, -3))
                )
            );
        }

        try {
            [$payment_address, $derivation_index] = $this->resolve_derived_address($order, $xPub, $network, $bitcoin_network);

            $payment_data['payment_address']  = $payment_address;
            $payment_data['derivation_index'] = $derivation_index;
            $payment_data['payment_uri']      = $this->build_payment_uri($order, $payment_address, $payment_data['crypto_amount']);
        } catch (\Throwable $e) {
            $clean = wp_strip_all_tags( $e->getMessage() );
            throw new PayCryptoMeException(
                \sprintf('Bitcoin Payment Processor: %s', esc_html( $clean )),
                0,
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- $e is the previous Throwable (arg 3), not output; the message above is already escaped.
                $e
            );
        }

        return $this->finalize($payment_data, $order);
    }

    /**
     * Single exit point for the on-chain payment_data — third-party seam mirroring
     * paycryptome_lightning_payment_data (add-on adjusts the final on-chain data here).
     */
    private function finalize(array $payment_data, \WC_Order $order): array
    {
        return apply_filters('paycryptome_bitcoin_payment_data', $payment_data, $order, $this->gateway);
    }

    private function resolve_bitcoin_network($network): NetworkInterface
    {
        return $network === 'mainnet'
            ? \BitWasp\Bitcoin\Network\NetworkFactory::bitcoin()
            : \BitWasp\Bitcoin\Network\NetworkFactory::bitcoinTestnet();
    }

    /**
     * Returns the address this order is paid to, persisting the payment record on first use.
     *
     * Mirrors resolve_derived_address()'s reuse branch and AbstractLightningProcessor::process():
     * WooCommerce reuses the same order across checkout retries and the order-pay endpoint, and the
     * order's own meta is written with add_meta_data(..., true) — so the address the customer first
     * saw must win, even if the merchant changes the configured one afterwards.
     *
     * insert_static_address() returning false means either "the INSERT failed" or "a row already
     * exists for this order" (its own exists_for_order() guard) — the latter happens when two
     * near-simultaneous requests for the same order (a double-click, two order-pay submissions)
     * both pass the first get_by_order_id() check before either has inserted. Re-reading here tells
     * the two apart: if a row is now there, the other request won the race and this order's payment
     * IS recorded — this request has nothing to fail about.
     *
     * @throws PayCryptoMePaymentException when the record cannot be persisted AND no row exists —
     *                                     the order meta would otherwise claim a payment the DB has
     *                                     no row for.
     */
    private function resolve_static_address(\WC_Order $order, string $address): string
    {
        $existing = $this->db->get_by_order_id((int) $order->get_id());

        if ($existing && !empty($existing['payment_address'])) {
            return $existing['payment_address'];
        }

        if ($this->db->insert_static_address((int) $order->get_id(), $address)) {
            return $address;
        }

        if ($existing = $this->existing_row_after_insert_conflict($order)) {
            return $existing['payment_address'];
        }

        throw new PayCryptoMePaymentException(
            \sprintf('Failed to persist fixed-address payment for order #%s', esc_html((string) $order->get_id())),
            esc_html__('We could not register your payment. Please try again or contact the store.', 'paycrypto-me-for-woocommerce')
        );
    }

    /**
     * A failed insert (`insert_static_address()`/`insert_address()` returning false) means either
     * "the INSERT failed" or "a row already exists for this order" (their own `exists_for_order()`
     * guard) — the latter happens when two near-simultaneous requests for the same order (a
     * double-click, two order-pay submissions) both pass the caller's initial `get_by_order_id()`
     * check before either has inserted. Shared by both resolve_*_address() methods so their
     * race-recovery shape (and which of the two failure classes it is) can't drift apart between
     * them.
     *
     * @return array{payment_address: string, derivation_index: mixed}|null The winning row, or
     *                                                                      null when this really
     *                                                                      was a write failure.
     */
    private function existing_row_after_insert_conflict(\WC_Order $order): ?array
    {
        $existing = $this->db->get_by_order_id((int) $order->get_id());

        if ($existing && !empty($existing['payment_address'])) {
            return $existing;
        }

        return null;
    }

    /**
     * Returns [payment_address, derivation_index]: reuses the order's existing reservation
     * when present, otherwise reserves an index, derives an address and persists it.
     *
     * @throws PayCryptoMeException on xPub/address persistence failure
     */
    private function resolve_derived_address(\WC_Order $order, string $xPub, $network, $bitcoin_network): array
    {
        $existing = $this->db->get_by_order_id((int) $order->get_id());

        if ($existing && !empty($existing['payment_address'])) {
            return [$existing['payment_address'], $existing['derivation_index']];
        }

        if (!$wallet_xpub_id = $this->db->get_wallet_xpubkey_id($xPub, $network)) {
            $wallet_xpub_id = $this->db->insert_or_get_wallet_xpubkey_id($xPub, $network);
        }

        if (!$wallet_xpub_id) {
            throw new PayCryptoMeException(
                \sprintf('Failed to persist wallet xPub for order #%s', esc_html( (string) $order->get_id() ))
            );
        }

        $order_id = (int) $order->get_id();
        [$payment_address, $derivation_index] = $this->reserve_and_derive_address($wallet_xpub_id, $xPub, $bitcoin_network, $order_id);

        try {
            if ($this->db->insert_address($order_id, $derivation_index, $payment_address, $wallet_xpub_id)) {
                return [$payment_address, $derivation_index];
            }

            $existing = $this->existing_row_after_insert_conflict($order);
            if (!$existing) {
                throw new PayCryptoMeException(
                    \sprintf('Failed to persist generated address for order #%s', esc_html( (string) $order_id ))
                );
            }
        } catch (\Throwable $error) {
            $this->release_after_failure($wallet_xpub_id, $derivation_index, $order_id, $error);
            throw $error;
        }

        // A competing order submission owns the winning row. Only refund our unused reservation.
        $winning_wallet = (int) ($existing['wallet_xpubkeys_id'] ?? 0);
        if ($winning_wallet !== $wallet_xpub_id || (int) $existing['derivation_index'] !== $derivation_index) {
            $this->db->release_derivation_index($wallet_xpub_id, $derivation_index);
        }
        return [$existing['payment_address'], $existing['derivation_index']];
    }

    private function reserve_and_derive_address(int $wallet_id, string $xpub, NetworkInterface $network, int $order_id): array
    {
        $logger = fn($message, $level) => $this->gateway->register_paycrypto_me_log($message, $level);
        for ($attempt = 1; ; ++$attempt) {
            $index = (int) $this->db->reserve_derivation_index_for_wallet($wallet_id);
            try {
                $address = $this->bitcoin_address_service->generate_address_from_xPub($xpub, $index, $network, null, $logger);
                return [$address, $index];
            } catch (InvalidTerminalChildException $error) {
                if (!$this->db->mark_derivation_index_invalid($wallet_id, $index)) {
                    // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This is an internal persistence failure; $error is the previous Throwable (arg 3), not rendered output.
                    throw new PayCryptoMeException('Failed to record the invalid terminal child.', 0, $error);
                    // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
                }
                $logger(\sprintf('Skipped invalid terminal child 0/%d for wallet #%d.', $index, $wallet_id), 'warning');
                if ($index === BitcoinAddressService::MAX_NON_HARDENED_INDEX) {
                    // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This is an internal exhaustion failure; $error is the previous Throwable (arg 3), not rendered output.
                    throw new PayCryptoMeException('Wallet has exhausted its non-hardened derivation indexes.', 0, $error);
                    // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
                }
                if ($attempt === self::MAX_TERMINAL_DERIVATION_ATTEMPTS) {
                    throw $error;
                }
            } catch (\Throwable $error) {
                $this->release_after_failure($wallet_id, $index, $order_id, $error);
                throw $error;
            }
        }
    }

    private function release_after_failure(int $wallet_id, int $index, int $order_id, \Throwable $error): void
    {
        $released = $this->db->release_derivation_index($wallet_id, $index);
        $this->gateway->register_paycrypto_me_log(
            \sprintf(
                '%s derivation index %d for wallet #%d after failure for order #%d: %s',
                // release_derivation_index() reports query success, not affected rows: a v3
                // reservation already marked invalid_terminal yields 0 without an error.
                $released ? 'Attempted to release' : 'Failed to release',
                $index,
                $wallet_id,
                $order_id,
                esc_html(wp_strip_all_tags($error->getMessage()))
            ),
            'error'
        );
    }

    private function build_payment_uri(\WC_Order $order, string $payment_address, $crypto_amount): string
    {
        $message = \sprintf(
            /* translators: 1: payment address, 2: order reference number. */
            __('Payment sent to %1$s, Order Reference #%2$s', 'paycrypto-me-for-woocommerce'),
            $payment_address,
            $order->get_order_number()
        );

        $uri = $this->bitcoin_address_service->build_bitcoin_payment_uri(
            message: $message,
            address: $payment_address,
            amount: $crypto_amount,
            label: $order->get_billing_first_name(),
        );

        return apply_filters('paycryptome_bitcoin_payment_uri', $uri, $order, $payment_address, $crypto_amount, $this->gateway);
    }
}
