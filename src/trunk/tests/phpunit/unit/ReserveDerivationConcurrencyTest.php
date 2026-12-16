<?php
use PHPUnit\Framework\TestCase;
use BitWasp\Bitcoin\Exceptions\InvalidDerivationException;
use BitWasp\Bitcoin\Key\Deterministic\HierarchicalKey;
use BitWasp\Bitcoin\Key\Factory\HierarchicalKeyFactory;
use BitWasp\Bitcoin\Network\NetworkFactory;
use PayCryptoMe\WooCommerce\BitcoinAddressService;
use PayCryptoMe\WooCommerce\BitcoinPaymentProcessor;
use PayCryptoMe\WooCommerce\DbInstaller;
use PayCryptoMe\WooCommerce\PayCryptoMeException;
use PayCryptoMe\WooCommerce\PayCryptoMeDBStatementsService;

// ABSPATH/__ fallbacks live in bootstrap.php / tests/_support/wp-helpers.php.

class FakeWPDBConcurrency
{
    public $prefix = 'wp_';
    public $last_query = '';
    public $inserted_rows = [];
    public $forceLockFail = false;

    // Simulated global lock map per lock name
    private static $locks = [];

    public function prepare($query /*, ...$args */)
    {
        $args = array_slice(func_get_args(), 1);
        if (count($args) === 0) {
            return $query;
        }
        // Very small placeholder replacement for %s/%d used in service
        return vsprintf($query, $args);
    }

    public function get_row($query, $output)
    {
        return ['db_name' => 'shop', 'case_mode' => '0'];
    }

    public function get_var($query)
    {
        $this->last_query = $query;

        $ql = strtoupper($query);
        if (strpos($ql, 'GET_LOCK(') !== false) {
            if ($this->forceLockFail) {
                return '0';
            }
            // extract lock name
            preg_match("/GET_LOCK\((?:'|\")?([^,'\"]+)(?:'|\")?,\s*(\d+)\)/i", $query, $m);
            $name = $m[1] ?? 'lock';
            // grant lock if not held
            if (!isset(self::$locks[$name]) || self::$locks[$name] === false) {
                self::$locks[$name] = true;
                return '1';
            }
            return '0';
        }

        if (strpos($ql, 'RELEASE_LOCK(') !== false) {
            preg_match("/RELEASE_LOCK\((?:'|\")?([^,'\"]+)(?:'|\")?\)/i", $query, $m);
            $name = $m[1] ?? 'lock';
            self::$locks[$name] = false;
            return '1';
        }

        if (strpos($ql, 'MAX(DERIVATION_INDEX)') !== false) {
            // parse wallet id from WHERE wallet_xpubkeys_id = %d
            preg_match('/wallet_xpubkeys_id\s*=\s*(\d+)/i', $query, $m);
            $wallet = isset($m[1]) ? (int)$m[1] : 0;
            $max = null;
            foreach ($this->inserted_rows as $r) {
                if ($r['wallet_xpubkeys_id'] === $wallet) {
                    $max = ($max === null) ? $r['derivation_index'] : max($max, $r['derivation_index']);
                }
            }
            return $max;
        }

        return null;
    }

    public function insert($table, $data, $formats = null)
    {
        $this->last_query = 'INSERT INTO ' . $table;
        $this->inserted_rows[] = $data;
        return 1; // success
    }

    public function delete($table, $where, $formats)
    {
        foreach ($this->inserted_rows as $key => $row) {
            if ($row == $where) {
                unset($this->inserted_rows[$key]);
                return 1;
            }
        }
        return 0;
    }

    public function query($query)
    {
        $this->last_query = $query;
        return true;
    }
}

class ReserveDerivationConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        global $wpdb;
        $wpdb = new FakeWPDBConcurrency();
        $GLOBALS['__options'] = [];
    }

    protected function tearDown(): void
    {
        $GLOBALS['__options'] = [];
    }

    public function test_sequential_reservations_increment_indexes()
    {
        global $wpdb;
        $svc = new PayCryptoMeDBStatementsService();

        $first = $svc->reserve_derivation_index_for_wallet(1, 1);
        $this->assertSame(0, $first, 'First reserved index should be 0');

        $second = $svc->reserve_derivation_index_for_wallet(1, 1);
        $this->assertSame(1, $second, 'Second reserved index should be 1');

        // verify that two rows were inserted with correct wallet id
        $this->assertCount(2, $wpdb->inserted_rows);
        $this->assertEquals(1, $wpdb->inserted_rows[0]['wallet_xpubkeys_id']);
        $this->assertEquals(0, $wpdb->inserted_rows[0]['derivation_index']);
        $this->assertEquals(1, $wpdb->inserted_rows[1]['derivation_index']);
    }

    /** @dataProvider child_failures */
    public function test_checkout_recovers_at_the_expected_index_and_reuses_the_committed_order(bool $permanent, bool $start_empty = false)
    {
        global $wpdb;
        // Exercise checkout before the admin upgrade hook has added the status column.
        $GLOBALS['__options'][DbInstaller::VERSION_OPTION] = '2';
        $db = $this->getMockBuilder(PayCryptoMeDBStatementsService::class)
            ->onlyMethods(['get_wallet_xpubkey_id', 'get_by_order_id', 'insert_address'])
            ->getMock();
        $db->method('get_wallet_xpubkey_id')->willReturn(7);
        if (!$start_empty) {
            $this->assertSame(0, $db->reserve_derivation_index_for_wallet(7));
        }
        $payments = [];
        $db->method('get_by_order_id')->willReturnCallback(
            static function ($order) use (&$payments) { return $payments[$order] ?? null; }
        );
        $db->method('insert_address')->willReturnCallback(
            static function ($order, $index, $address, $wallet) use (&$payments) {
                $payments[$order] = ['derivation_index' => $index, 'payment_address' => $address];
                return true;
            }
        );

        $vector = json_decode(file_get_contents(__DIR__ . '/../../vectors/bitcoin_addresses.json'), true)[0];
        $xpub = $vector['xpub'];
        $branch = (new HierarchicalKeyFactory())->fromExtended($xpub, NetworkFactory::bitcoin())->deriveChild(0);
        $attempted = [];
        $chain = $this->createMock(HierarchicalKey::class);
        $chain->method('getPublicKey')->willReturn($branch->getPublicKey());
        $chain->method('toExtendedPublicKey')->willReturn($branch->toExtendedPublicKey(NetworkFactory::bitcoin()));
        $chain->method('deriveChild')->willReturnCallback(static function ($index) use ($branch, &$attempted, $permanent) {
            $attempted[] = $index;
            if (!$permanent && count($attempted) === 1) {
                throw new RuntimeException('Injected temporary failure');
            }
            if ($permanent && $index < 2) {
                throw new InvalidDerivationException('Injected invalid child');
            }
            return $branch->deriveChild($index);
        });
        // Leave derivePath real so the identical fixture exercises the pre-fix processor as well.
        $account = $this->getMockBuilder(HierarchicalKey::class)->disableOriginalConstructor()
            ->onlyMethods(['getDepth', 'deriveChild'])->getMock();
        $account->method('getDepth')->willReturn(3);
        $account->method('deriveChild')->with(0)->willReturn($chain);
        $factory = $this->createMock(HierarchicalKeyFactory::class);
        $factory->method('fromExtended')->willReturn($account);

        $gateway = $this->createMock(WC_Payment_Gateway::class);
        $gateway->method('get_option')->willReturnCallback(
            static fn ($key, $default = null) => $key === 'network_identifier' ? $xpub : $default
        );
        $processor = new BitcoinPaymentProcessor($gateway, new BitcoinAddressService($factory), $db);
        $order = $this->createMock(WC_Order::class);
        $order->method('get_id')->willReturn(42);
        $results = [];
        $checkout_count = $permanent ? 2 : 3;
        for ($checkout = 0; $checkout < $checkout_count; ++$checkout) {
            try {
                $results[] = $processor->process($order, ['crypto_amount' => 1]);
            } catch (PayCryptoMeException $error) {
                // Collect both attempts: releasing the invalid reservation selected [1, 1].
                $results[] = $error->getMessage();
            }
        }
        $expected_index = $permanent ? 2 : 1;
        $this->assertSame($start_empty ? [0, 1, 2] : [1, $expected_index], $attempted);
        if (!$permanent) {
            $this->assertStringContainsString('Injected temporary failure', array_shift($results));
        }
        $this->assertSame(range(0, $expected_index), array_column($wpdb->inserted_rows, 'derivation_index'));
        $this->assertSame($expected_index, $payments[42]['derivation_index']);
        $this->assertSame($vector['addresses'][$expected_index]['address'], $payments[42]['payment_address']);
        foreach ($results as $result) {
            $this->assertIsArray($result);
            $this->assertSame($payments[42]['derivation_index'], $result['derivation_index']);
            $this->assertSame($payments[42]['payment_address'], $result['payment_address']);
        }
        $this->assertSame($expected_index + 1, $db->reserve_derivation_index_for_wallet(7));
        $this->assertSame(0, $db->reserve_derivation_index_for_wallet(8));
    }

    public static function child_failures(): array
    {
        return [
            'permanent terminal rejection' => [true],
            'transient backend failure' => [false],
            'two consecutive invalid children in one checkout' => [true, true],
        ];
    }

    public function test_lock_failure_throws_exception()
    {
        global $wpdb;
        $wpdb->forceLockFail = true;

        $this->expectException(\RuntimeException::class);
        $svc = new PayCryptoMeDBStatementsService();
        $svc->reserve_derivation_index_for_wallet(2, 1);
    }
}
