<?php

use PayCryptoMe\WooCommerce\BitcoinAddressService;
use PayCryptoMe\WooCommerce\BitcoinPaymentProcessor;
use PayCryptoMe\WooCommerce\DbInstaller;
use PayCryptoMe\WooCommerce\InvalidTerminalChildException;
use PayCryptoMe\WooCommerce\PayCryptoMeBitcoinGatewayActivate;
use PayCryptoMe\WooCommerce\PayCryptoMeDBStatementsService;
use PayCryptoMe\WooCommerce\WC_Gateway_PayCryptoMe;

class InvalidChildAllocationTest extends SchemaTestCase
{
    /** @dataProvider checkout_schemas */
    public function test_an_interleaved_reservation_survives_the_invalid_child_retry(bool $before_upgrade): void
    {
        if ($before_upgrade) {
            $prefix = $this->reserve_prefix();
            $this->install_frozen_schema(dirname(__DIR__) . '/schema/v2.sql', $prefix);
            update_option(DbInstaller::VERSION_OPTION, '2');
        } else {
            $prefix = $this->fresh_install();
        }
        $this->with_prefix($prefix, function () use ($prefix, $before_upgrade) {
            $db = new PayCryptoMeDBStatementsService();
            $xpub = 'xpub_fixture_' . $prefix;
            $wallet = $db->insert_wallet_xpubkey($xpub, 'mainnet');
            $this->assertIsInt($wallet);
            // An ordinary refund leaves index 0 available to checkout on both schemas.
            $this->assertSame(0, $db->reserve_derivation_index_for_wallet($wallet));
            $this->assertTrue($db->release_derivation_index($wallet, 0));
            $gateway = $this->createMock(WC_Gateway_PayCryptoMe::class);
            $gateway->method('get_option')->willReturnCallback(
                static fn ($key, $default = null) => $key === 'network_identifier' ? $xpub : $default
            );
            $order = $this->createMock(WC_Order::class);
            $order_id = random_int(100000, 2000000000);
            $order->method('get_id')->willReturn($order_id);

            $addresses = $this->createMock(BitcoinAddressService::class);
            $addresses->method('validate_extended_pubkey')->willReturn(true);
            $addresses->expects($this->exactly(2))->method('generate_address_from_xPub')
                ->willReturnCallback(function ($xpub, $index) use ($db, $wallet, $order_id, $prefix) {
                    if ($index === 0) {
                        // The first worker has reserved 0 and released its lock. Finish a
                        // competing order on a different connection before reporting invalidity.
                        global $wpdb;
                        $first = $wpdb;
                        $second = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
                        $second->prefix = $prefix;
                        $wpdb = $second;
                        try {
                            $competing = $db->reserve_derivation_index_for_wallet($wallet, 0);
                            $this->assertSame(1, $competing);
                            $this->assertTrue($db->insert_address($order_id + 1, $competing, 'address-0/1', $wallet));
                        } finally {
                            $wpdb = $first;
                            $second->close();
                        }
                        throw new InvalidTerminalChildException('Injected invalid 0/0');
                    }
                    return 'address-0/' . $index;
                });

            $processor = new BitcoinPaymentProcessor($gateway, $addresses, $db);
            $processor->process($order, ['crypto_amount' => 1]);
            $retry = $processor->process($order, ['crypto_amount' => 1]);
            $this->assertSame('address-0/2', $retry['payment_address']);
            $this->assertSame(2, (int) $retry['derivation_index']);
            $this->assertSame('address-0/1', $db->get_by_order_id($order_id + 1)['payment_address']);
            $indexes = $prefix . PayCryptoMeBitcoinGatewayActivate::TABLE_DERIVATION_INDEXES;
            global $wpdb;
            if ($before_upgrade) {
                // Legacy rows, including a known skip, acquire the default during dbDelta.
                $this->assertTrue(DbInstaller::install());
            } else {
                // Even an accidental cleanup for this exact wallet and index must preserve it.
                $this->assertTrue($db->release_derivation_index($wallet, 0));
                $this->assertSame('', $wpdb->last_error);
            }
            $this->assertSame(
                [$before_upgrade ? 'allocated' : 'invalid_terminal', 'allocated', 'allocated'],
                $wpdb->get_col("SELECT status FROM `$indexes` ORDER BY derivation_index")
            );
            $this->assertSame([0, 1, 2], array_map('intval', $wpdb->get_col("SELECT derivation_index FROM `$indexes` ORDER BY derivation_index")));
            $other_wallet = $db->insert_wallet_xpubkey('xpub_other_' . $prefix, 'mainnet');
            $this->assertIsInt($other_wallet);
            $this->assertSame(0, $db->reserve_derivation_index_for_wallet($other_wallet, 0));
        });
    }

    public static function checkout_schemas(): array
    {
        return ['current schema' => [false], 'checkout on v2 before upgrading to v3' => [true]];
    }

    public function test_exhaustion_leaves_the_last_reservation_intact(): void
    {
        $prefix = $this->fresh_install();
        $this->with_prefix($prefix, function () use ($prefix) {
            global $wpdb;
            $db = new PayCryptoMeDBStatementsService();
            $wallet = $db->insert_wallet_xpubkey('xpub_limit_' . $prefix, 'mainnet');
            $this->assertIsInt($wallet);
            $indexes = $prefix . PayCryptoMeBitcoinGatewayActivate::TABLE_DERIVATION_INDEXES;
            $this->assertSame(1, $wpdb->insert($indexes, ['derivation_index' => 2147483646, 'wallet_xpubkeys_id' => $wallet]));
            $this->assertSame(2147483647, $db->reserve_derivation_index_for_wallet($wallet, 0));
            try {
                $db->reserve_derivation_index_for_wallet($wallet, 0);
                $this->fail('The wallet should be exhausted.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('exhausted', $error->getMessage());
            }
            $this->assertSame([2147483646, 2147483647], array_map('intval', $wpdb->get_col(
                "SELECT derivation_index FROM `$indexes` ORDER BY derivation_index"
            )));
        });
    }
}
