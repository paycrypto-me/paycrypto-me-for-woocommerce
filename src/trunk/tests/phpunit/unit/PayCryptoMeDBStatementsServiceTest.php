<?php
use PHPUnit\Framework\TestCase;
use PayCryptoMe\WooCommerce\DbInstaller;
use PayCryptoMe\WooCommerce\PayCryptoMeDBStatementsService;

// __() fallback lives in tests/_support/wp-helpers.php.

class FakeWPDB
{
    public $insert_id = 0;
    public $prefix = 'wp_';
    public $last_query = '';
    public $lock_result = '1';
    public $maximum = null;
    public $maximum_read_error = '';
    public $last_error = '';
    public $release_lock_result = '1';
    public array $lock_queries = [];
    public $release_lock_calls = 0;
    public bool $suppressing_errors = false;
    public array $suppress_errors_calls = [];
    public $insert_result = 1;

    public function prepare($query /*, ...$args */)
    {
        $args = array_slice(func_get_args(), 1);
        if (count($args) === 0) {
            return $query;
        }
        // Use vsprintf to expand %s/%d placeholders for test purposes
        return vsprintf(str_replace('%i', '%s', $query), $args);
    }

    public ?array $order_row_result = null;

    public function get_row($query, $output = ARRAY_A)
    {
        $this->last_query = $query;

        if (str_contains($query, '@@lower_case_table_names')) {
            return ['db_name' => 'shop', 'case_mode' => '0'];
        }

        // Emulate lookup by xpub/network
        if (stripos($query, 'FROM wp_paycrypto_me_bitcoin_wallet_xpubkeys') !== false) {
            return ['id' => 321];
        }

        if (stripos($query, 'FROM wp_paycrypto_me_bitcoin_transactions_data') !== false) {
            return $this->order_row_result;
        }

        // No matching row for other queries
        return null;
    }

    public function get_var($query)
    {
        $this->last_query = $query;

        if (stripos($query, 'GET_LOCK') !== false) {
            $this->lock_queries[] = $query;
            return $this->lock_result;
        }

        if (stripos($query, 'MAX(derivation_index)') !== false) {
            $this->last_error = $this->maximum_read_error;
            return $this->maximum;
        }

        if (stripos($query, 'RELEASE_LOCK') !== false) {
            $this->lock_queries[] = $query;
            $this->release_lock_calls++;
            return $this->release_lock_result;
        }

        return null;
    }

    public array $insert_calls = [];

    public function insert($table, $data, $formats = null)
    {
        $this->last_query = 'INSERT INTO ' . $table;
        $this->insert_calls[] = ['table' => $table, 'data' => $data];
        // return 1 on success
        return $this->insert_result;
    }

    public function suppress_errors($suppress = true)
    {
        $previous = $this->suppressing_errors;
        $this->suppressing_errors = (bool) $suppress;
        $this->suppress_errors_calls[] = (bool) $suppress;
        return $previous;
    }

    public array $delete_calls = [];
    public array $update_calls = [];
    public $update_result = 1;
    public $delete_result = 1;

    public function update($table, $data, $where, $format, $where_format)
    {
        $this->update_calls[] = [$table, $data, $where];
        return $this->update_result;
    }

    public function delete($table, $where, $where_format = null)
    {
        $this->delete_calls[] = ['table' => $table, 'where' => $where];
        return $this->delete_result;
    }

    public $query_result = true;

    public function query($query)
    {
        $this->last_query = $query;
        return $this->query_result;
    }
}

class PayCryptoMeDBStatementsServiceTest extends TestCase
{
    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new FakeWPDB();
        $GLOBALS['__wp_cache_store'] = [];
        $GLOBALS['__options'] = [];
    }

    protected function tearDown(): void
    {
        $GLOBALS['__options'] = [];
    }

    public function test_insert_wallet_xpubkey_returns_insert_id()
    {
        global $wpdb;
        $wpdb->insert_id = 123;

        $svc = new PayCryptoMeDBStatementsService();
        $id = $svc->insert_wallet_xpubkey('xpub_test', 'mainnet');

        $this->assertIsInt($id);
        $this->assertEquals(123, $id);
    }

    /** @dataProvider wallet_write_results */
    public function test_wallet_identity_depends_on_success_and_positive_id($affected, $id, $expected)
    {
        global $wpdb;
        $wpdb->query_result = $affected;
        $wpdb->insert_id = $id;
        $service = new PayCryptoMeDBStatementsService();
        $this->assertSame($expected, $service->insert_or_get_wallet_xpubkey_id('xpub_test', 'mainnet'));
    }

    public static function wallet_write_results(): array
    {
        return [
            'inserted' => [1, 7, 7],
            'existing wallet, zero changed rows' => [0, 9, 9],
            'failed query with a stale ID' => [false, 8, false],
            'missing wallet ID' => [1, 0, false],
        ];
    }

    public function test_get_wallet_xpubkey_id_returns_id()
    {
        $svc = new PayCryptoMeDBStatementsService();
        $id = $svc->get_wallet_xpubkey_id('xpub_test', 'mainnet');

        $this->assertIsInt($id);
        $this->assertEquals(321, $id);
    }

    public function test_reserve_derivation_index_for_wallet_returns_zero_and_inserts()
    {
        $svc = new PayCryptoMeDBStatementsService();

        $next = $svc->reserve_derivation_index_for_wallet(1, 1);

        $this->assertSame(0, $next, 'First reserved derivation index should be 0');
    }

    public function test_last_non_hardened_index_can_be_reserved()
    {
        global $wpdb;
        $wpdb->maximum = '2147483646';
        $this->assertSame(2147483647, (new PayCryptoMeDBStatementsService())->reserve_derivation_index_for_wallet(1));
        $this->assertSame(2147483647, $wpdb->insert_calls[0]['data']['derivation_index']);
    }

    /** @dataProvider unavailable_maxima */
    public function test_unavailable_index_frees_lock_without_inserting($maximum, $read_error, $diagnostic)
    {
        global $wpdb;
        $wpdb->maximum = $maximum;
        $wpdb->maximum_read_error = $read_error;
        try {
            (new PayCryptoMeDBStatementsService())->reserve_derivation_index_for_wallet(1);
            $this->fail('Allocation should have failed.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString($diagnostic, $error->getMessage());
        }
        $this->assertSame([], $wpdb->insert_calls);
        $this->assertSame(1, $wpdb->release_lock_calls);
    }

    public static function unavailable_maxima(): array
    {
        return [
            'last child consumed' => ['2147483647', '', 'exhausted'],
            'historical unsigned BIGINT beyond PHP int' => ['18446744073709551615', '', 'exhausted'],
            'query failure returning SQL NULL' => [null, 'read failed', 'Failed to read'],
        ];
    }

    public function test_database_lock_error_never_inserts_or_releases()
    {
        global $wpdb;
        $wpdb->lock_result = null;
        try {
            (new PayCryptoMeDBStatementsService())->reserve_derivation_index_for_wallet(1);
            $this->fail('Expected a database error.');
        } catch (RuntimeException $error) {
            $this->assertSame('Database failed to acquire the wallet lock.', $error->getMessage());
        }
        $this->assertSame([], $wpdb->insert_calls);
        $this->assertSame(0, $wpdb->release_lock_calls);
    }

    /** @dataProvider failed_reservation_writes */
    public function test_insert_failure_releases_the_exact_acquired_lock($result)
    {
        global $wpdb;
        $wpdb->insert_result = $result;
        try {
            (new PayCryptoMeDBStatementsService())->reserve_derivation_index_for_wallet(1, 7);
            $this->fail('Expected an insert error.');
        } catch (RuntimeException $error) {
            $this->assertSame('Failed to insert derivation index.', $error->getMessage());
        }
        $this->assertSame(1, preg_match('/GET_LOCK\((pcm_w_[a-f0-9]{56}), 7\)/', $wpdb->lock_queries[0], $matches));
        $this->assertSame('SELECT RELEASE_LOCK(' . $matches[1] . ')', $wpdb->lock_queries[1]);
    }

    public static function failed_reservation_writes(): array
    {
        return ['database error' => [false], 'no row inserted' => [0]];
    }

    public function test_reserve_derivation_index_for_wallet_ignores_release_lock_failure()
    {
        global $wpdb;
        $wpdb->release_lock_result = '0';

        $svc = new PayCryptoMeDBStatementsService();
        $next = $svc->reserve_derivation_index_for_wallet(1, 1);

        // RELEASE_LOCK runs in a `finally` block whose return value is never checked —
        // characterizing today's behavior: a failed release does not fail the
        // reservation, nor is it surfaced anywhere (no exception, no log).
        $this->assertSame(0, $next);
        $this->assertSame(1, $wpdb->release_lock_calls);
    }

    public function test_insert_address_returns_true_when_order_missing()
    {
        $svc = new PayCryptoMeDBStatementsService();

        // choose an order id that our FakeWPDB does not return
        $result = $svc->insert_address(1000, 0, 'tb1address', 1);

        $this->assertTrue($result);
    }

    public function test_insert_address_suppresses_database_output_and_restores_previous_setting()
    {
        global $wpdb;
        $wpdb->insert_result = false;
        $svc = new PayCryptoMeDBStatementsService();

        $this->assertFalse($svc->insert_address(1001, 0, 'tb1address', 1));
        $this->assertSame([true, false], $wpdb->suppress_errors_calls);
        $this->assertFalse($wpdb->suppressing_errors);
    }

    public function test_get_by_order_id_uses_left_join_not_inner_join()
    {
        global $wpdb;
        $svc = new PayCryptoMeDBStatementsService();

        $svc->get_by_order_id(3000);

        // FakeWPDB returns null regardless of the SQL text, so nothing else here would catch a
        // regression back to INNER JOIN — which would silently drop every fixed-address row. See
        // the real-MySQL read-path proof in tests/integration/SchemaFixedAddressReadTest.php.
        $this->assertStringContainsStringIgnoringCase('LEFT JOIN', $wpdb->last_query);
        $this->assertStringNotContainsStringIgnoringCase('INNER JOIN', $wpdb->last_query);
    }

    public function test_insert_static_address_uses_the_sentinel_wallet_id()
    {
        global $wpdb;
        $svc = new PayCryptoMeDBStatementsService();

        $this->assertTrue($svc->insert_static_address(2000, 'bc1qstatic'));

        $this->assertCount(1, $wpdb->insert_calls);
        $this->assertSame('wp_paycrypto_me_bitcoin_transactions_data', $wpdb->insert_calls[0]['table']);
        $this->assertSame(
            [
                'order_id' => 2000,
                'payment_address' => 'bc1qstatic',
                'derivation_index_id' => 0,
                'wallet_xpubkeys_id' => 0,
            ],
            $wpdb->insert_calls[0]['data']
        );
        // Zero can never collide with a real wallet row (wallet_xpubkeys.id is AUTO_INCREMENT,
        // starting at 1), so `WHERE wallet_xpubkeys_id = 0` selects exactly these payments.
        $this->assertSame(0, PayCryptoMeDBStatementsService::WALLET_ID_STATIC_ADDRESS);
    }

    public function test_reset_derivation_indexes_truncates()
    {
        $svc = new PayCryptoMeDBStatementsService();
        $res = $svc->reset_derivation_indexes();
        $this->assertTrue($res);
    }

    public function test_release_derivation_index_deletes_the_reserved_row()
    {
        global $wpdb;
        $GLOBALS['__options'][DbInstaller::VERSION_OPTION] = '2';
        $svc = new PayCryptoMeDBStatementsService();

        $this->assertTrue($svc->mark_derivation_index_invalid(1, 4));
        $this->assertSame([], $wpdb->update_calls);
        $result = $svc->release_derivation_index(1, 5);

        $this->assertTrue($result);
        $this->assertCount(1, $wpdb->delete_calls);
        $this->assertSame(
            ['derivation_index' => 5, 'wallet_xpubkeys_id' => 1],
            $wpdb->delete_calls[0]['where']
        );
    }

    public function test_current_schema_marks_and_releases_only_allocated_reservations()
    {
        global $wpdb;
        $GLOBALS['__options'][DbInstaller::VERSION_OPTION] = DbInstaller::DB_VERSION;
        $svc = new PayCryptoMeDBStatementsService();
        $table = 'wp_paycrypto_me_bitcoin_derivation_indexes';
        $where = ['derivation_index' => 5, 'wallet_xpubkeys_id' => 1, 'status' => 'allocated'];

        $this->assertTrue($svc->mark_derivation_index_invalid(1, 5));
        $this->assertSame([[$table, ['status' => 'invalid_terminal'], $where]], $wpdb->update_calls);
        $this->assertTrue($svc->release_derivation_index(1, 5));
        $this->assertSame([['table' => $table, 'where' => $where]], $wpdb->delete_calls);
    }

    public function test_mark_derivation_index_invalid_suppresses_database_output_and_restores_previous_setting()
    {
        global $wpdb;
        $GLOBALS['__options'][DbInstaller::VERSION_OPTION] = DbInstaller::DB_VERSION;
        $wpdb->update_result = false;
        $svc = new PayCryptoMeDBStatementsService();

        $this->assertFalse($svc->mark_derivation_index_invalid(1, 5));
        $this->assertSame([true, false], $wpdb->suppress_errors_calls);
        $this->assertFalse($wpdb->suppressing_errors);
    }

    public function test_release_derivation_index_suppresses_database_output_and_restores_previous_setting()
    {
        global $wpdb;
        $GLOBALS['__options'][DbInstaller::VERSION_OPTION] = DbInstaller::DB_VERSION;
        $wpdb->delete_result = false;
        $svc = new PayCryptoMeDBStatementsService();

        $this->assertFalse($svc->release_derivation_index(1, 5));
        $this->assertSame([true, false], $wpdb->suppress_errors_calls);
        $this->assertFalse($wpdb->suppressing_errors);
    }

    public function test_get_by_order_id_does_not_cache_a_miss()
    {
        // Front C3: the read guard already treats a cached null as a miss, so caching null is a
        // no-op today — but a live trap for whoever later "tidies" that guard. Only a positive row
        // may be cached, or a caller re-reading after losing an insert race (BitcoinPaymentProcessor)
        // would get a stale null for 300 seconds.
        $svc = new PayCryptoMeDBStatementsService();

        $result = $svc->get_by_order_id(4000);

        $this->assertNull($result);
        $this->assertArrayNotHasKey('paycrypto_me:paycrypto_order_4000', $GLOBALS['__wp_cache_store']);
    }

    public function test_get_by_order_id_caches_a_hit()
    {
        global $wpdb;
        $wpdb->order_row_result = ['payment_address' => '1CachedAddr'];

        $svc = new PayCryptoMeDBStatementsService();
        $result = $svc->get_by_order_id(4001);

        $this->assertSame(['payment_address' => '1CachedAddr'], $result);
        $this->assertSame(
            ['payment_address' => '1CachedAddr'],
            $GLOBALS['__wp_cache_store']['paycrypto_me:paycrypto_order_4001']
        );
    }

    public function test_db_installer_tables_are_disjoint_and_non_empty()
    {
        $this->assertNotEmpty(\PayCryptoMe\WooCommerce\PayCryptoMeBitcoinGatewayActivate::TABLES);
        $this->assertNotEmpty(\PayCryptoMe\WooCommerce\PayCryptoMeLightningGatewayActivate::TABLES);
        $this->assertSame(
            [],
            array_intersect(
                \PayCryptoMe\WooCommerce\PayCryptoMeBitcoinGatewayActivate::TABLES,
                \PayCryptoMe\WooCommerce\PayCryptoMeLightningGatewayActivate::TABLES
            )
        );
        $this->assertCount(4, \PayCryptoMe\WooCommerce\DbInstaller::tables());
    }
}
