<?php
use PHPUnit\Framework\TestCase;
use PayCryptoMe\WooCommerce\BitcoinAddressService;
use BitWasp\Bitcoin\Bitcoin;
use BitWasp\Bitcoin\Crypto\EcAdapter\EcAdapterFactory;
use BitWasp\Bitcoin\Crypto\EcAdapter\Impl\PhpEcc\Key\PublicKey as PhpEccPublicKey;
use BitWasp\Bitcoin\Crypto\EcAdapter\Impl\Secp256k1\Key\PublicKey as NativePublicKey;
use BitWasp\Bitcoin\Exceptions\InvalidDerivationException;
use BitWasp\Bitcoin\Key\Deterministic\HierarchicalKey;
use BitWasp\Bitcoin\Key\Factory\HierarchicalKeyFactory;
use BitWasp\Buffertools\Buffer;
use PayCryptoMe\WooCommerce\InvalidTerminalChildException;
use BitWasp\Bitcoin\Network\NetworkFactory;

class BitcoinAddressServiceTest extends TestCase
{
    /**
     * @dataProvider invalid_non_hardened_index_provider
     */
    public function test_generate_address_rejects_indices_outside_non_hardened_range(int $index): void
    {
        $hdFactory = $this->getMockBuilder(\BitWasp\Bitcoin\Key\Factory\HierarchicalKeyFactory::class)
            ->onlyMethods(['fromExtended'])
            ->disableOriginalConstructor()
            ->getMock();
        $hdFactory->expects($this->never())->method('fromExtended');

        $service = new BitcoinAddressService($hdFactory);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('between 0 and 2147483647 for non-hardened BIP-32 derivation');

        $service->generate_address_from_xPub('xpub_fake', $index, NetworkFactory::bitcoin());
    }

    public function invalid_non_hardened_index_provider(): array
    {
        return [
            'negative index' => [-1],
            'first hardened index' => [2147483648],
            'large integer' => [PHP_INT_MAX],
        ];
    }

    /** @dataProvider invalid_children */
    public function test_exact_path_reports_the_component_that_failed(bool $terminal, bool $infinity): void
    {
        $account = $this->createMock(HierarchicalKey::class);
        $account->method('getDepth')->willReturn(3);
        $branch = $this->createMock(HierarchicalKey::class);
        if ($terminal) {
            $account->expects($this->once())->method('deriveChild')->with(0)->willReturn($branch);
        } else {
            $branch->expects($this->never())->method('deriveChild');
        }

        // Index zero in BOTH positions. The distinction must come from the call site.
        $failure = ($terminal ? $branch : $account)->expects($this->once())->method('deriveChild')->with(0);
        if ($infinity) {
            $generator = Bitcoin::getGenerator();
            $adapter = EcAdapterFactory::getPhpEcc(Bitcoin::getMath(), $generator);
            $key = new PhpEccPublicKey($adapter, $generator, true);
            // G + (n-1)G tests the installed tweakAdd backend without searching for an HMAC.
            $point_key = $key->tweakAdd(gmp_sub($generator->getOrder(), 1));
            $this->assertTrue($point_key->getPoint()->isInfinity());
            $invalid = $this->createMock(HierarchicalKey::class);
            $invalid->method('getPublicKey')->willReturn($point_key);
            $invalid->expects($this->never())->method('deriveChild');
            $failure->willReturn($invalid);
        } else {
            $failure->willThrowException(new InvalidDerivationException('Rejected offset'));
        }

        $factory = $this->createMock(HierarchicalKeyFactory::class);
        $factory->method('fromExtended')->willReturn($account);
        $service = $this->getMockBuilder(BitcoinAddressService::class)->setConstructorArgs([$factory])
            ->onlyMethods(['convert_extended_pubkey_prefix'])->getMock();
        $service->method('convert_extended_pubkey_prefix')->willReturn('xpub_fixture');
        try {
            $service->generate_address_from_xPub('xpub_fixture', 0, NetworkFactory::bitcoin());
            $this->fail('An exact path with an invalid component must fail.');
        } catch (InvalidDerivationException|InvalidTerminalChildException $error) {
            $this->assertSame($terminal, $error instanceof InvalidTerminalChildException);
            $this->assertSame($terminal, $error instanceof \PayCryptoMe\WooCommerce\PayCryptoMeException);
            $this->assertInstanceOf(InvalidDerivationException::class, $error->getPrevious());
            $this->assertStringContainsString($terminal ? '0/0' : 'external chain child 0', $error->getMessage());
        }
    }

    public static function invalid_children(): array
    {
        return [
            'invalid branch scalar' => [false, false],
            'invalid terminal scalar' => [true, false],
            'branch infinity' => [false, true],
            'terminal infinity' => [true, true],
        ];
    }

    public function test_ambiguous_native_error_for_a_valid_child_is_retryable(): void
    {
        $network = NetworkFactory::bitcoin();
        $vector = json_decode(file_get_contents(__DIR__ . '/../../vectors/bitcoin_addresses.json'), true)[0];
        $xpub = $vector['xpub'];
        $external = (new HierarchicalKeyFactory())->fromExtended($xpub, $network)->deriveChild(0);
        $account = $this->createMock(HierarchicalKey::class);
        $account->method('getDepth')->willReturn(3);
        $branch = $this->createMock(HierarchicalKey::class);
        $account->method('deriveChild')->with(0)->willReturn($branch);
        // Simulate the native failure even on a GMP-only installation. PhpEcc replays real 0/5.
        $error = new RuntimeException('Secp256k1: tweak add failed.');
        $branch->method('getPublicKey')->willReturn($this->createMock(NativePublicKey::class));
        $branch->expects($this->once())->method('toExtendedPublicKey')->willReturn($external->toExtendedPublicKey($network));
        $branch->method('deriveChild')->with(5)->willThrowException($error);
        $factory = $this->createMock(HierarchicalKeyFactory::class);
        $factory->method('fromExtended')->willReturn($account);
        try {
            (new BitcoinAddressService($factory))->generate_address_from_xPub($xpub, 5, $network);
            $this->fail('Expected original backend failure.');
        } catch (RuntimeException $reported) {
            $this->assertSame($error, $reported);
        }
    }

    public function test_native_error_confirmed_as_infinity_by_phpecc_probe_throws_invalid_terminal_child(): void
    {
        $network = NetworkFactory::bitcoin();
        $vector = json_decode(file_get_contents(__DIR__ . '/../../vectors/bitcoin_addresses.json'), true)[0];
        $xpub = $vector['xpub'];
        $account = $this->createMock(HierarchicalKey::class);
        $account->method('getDepth')->willReturn(3);
        $branch = $this->createMock(HierarchicalKey::class);
        $account->method('deriveChild')->with(0)->willReturn($branch);

        $native_error = new RuntimeException('Secp256k1: tweak add failed.');
        $branch->method('getPublicKey')->willReturn($this->createMock(NativePublicKey::class));
        $branch->method('deriveChild')->with(5)->willThrowException($native_error);

        $generator = Bitcoin::getGenerator();
        $adapter = EcAdapterFactory::getPhpEcc(Bitcoin::getMath(), $generator);
        $infinity_key = (new PhpEccPublicKey($adapter, $generator, true))->tweakAdd(gmp_sub($generator->getOrder(), 1));
        $this->assertTrue($infinity_key->getPoint()->isInfinity());
        $probe_child = $this->createMock(HierarchicalKey::class);
        $probe_child->method('getPublicKey')->willReturn($infinity_key);

        $factory = $this->createMock(HierarchicalKeyFactory::class);
        $factory->method('fromExtended')->willReturn($account);

        $service = $this->getMockBuilder(BitcoinAddressService::class)
            ->setConstructorArgs([$factory])
            ->onlyMethods(['probe_native_child_with_phpecc'])
            ->getMock();
        $service->expects($this->once())
            ->method('probe_native_child_with_phpecc')
            ->with($branch, 5, $network)
            ->willReturn($probe_child);

        try {
            $service->generate_address_from_xPub($xpub, 5, $network);
            $this->fail('Expected confirmed terminal infinity to throw InvalidTerminalChildException.');
        } catch (InvalidTerminalChildException $reported) {
            $this->assertStringContainsString('0/5', $reported->getMessage());
            $this->assertInstanceOf(InvalidDerivationException::class, $reported->getPrevious());
            $this->assertSame($native_error, $reported->getPrevious()->getPrevious());
        }
    }

    public function test_native_error_is_preserved_when_phpecc_confirmation_probe_throws_unexpectedly(): void
    {
        $network = NetworkFactory::bitcoin();
        $vector = json_decode(file_get_contents(__DIR__ . '/../../vectors/bitcoin_addresses.json'), true)[0];
        $xpub = $vector['xpub'];
        $account = $this->createMock(HierarchicalKey::class);
        $account->method('getDepth')->willReturn(3);
        $branch = $this->createMock(HierarchicalKey::class);
        $account->method('deriveChild')->with(0)->willReturn($branch);

        $native_error = new RuntimeException('Secp256k1: tweak add failed.');
        $branch->method('getPublicKey')->willReturn($this->createMock(NativePublicKey::class));
        $branch->method('deriveChild')->with(5)->willThrowException($native_error);

        $factory = $this->createMock(HierarchicalKeyFactory::class);
        $factory->method('fromExtended')->willReturn($account);

        $service = $this->getMockBuilder(BitcoinAddressService::class)
            ->setConstructorArgs([$factory])
            ->onlyMethods(['probe_native_child_with_phpecc'])
            ->getMock();
        $service->expects($this->once())
            ->method('probe_native_child_with_phpecc')
            ->willThrowException(new RuntimeException('Secondary PhpEcc probe failure'));

        try {
            $service->generate_address_from_xPub($xpub, 5, $network);
            $this->fail('Expected original native RuntimeException to be preserved.');
        } catch (RuntimeException $reported) {
            $this->assertSame($native_error, $reported);
        }
    }

    public function test_prefix_map_contains_expected_keys()
    {
        $svc = new BitcoinAddressService();
        $map = $svc->get_prefix_map();

        $this->assertArrayHasKey('xpub', $map);
        $this->assertArrayHasKey('ypub', $map);
        $this->assertArrayHasKey('zpub', $map);
        $this->assertEquals('p2wpkh', $map['zpub']['type']);
    }

    public function test_generate_address_rejects_an_unsupported_extended_public_key_prefix_before_derivation(): void
    {
        $hdFactory = $this->getMockBuilder(\BitWasp\Bitcoin\Key\Factory\HierarchicalKeyFactory::class)
            ->onlyMethods(['fromExtended'])
            ->disableOriginalConstructor()
            ->getMock();
        $hdFactory->expects($this->never())->method('fromExtended');

        $service = new BitcoinAddressService($hdFactory);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported extended public key prefix: qpub');

        $service->generate_address_from_xPub('qpub_fake', 0, NetworkFactory::bitcoin());
    }

    public function test_generate_address_rejects_an_unknown_forced_type_before_derivation(): void
    {
        $hdFactory = $this->getMockBuilder(\BitWasp\Bitcoin\Key\Factory\HierarchicalKeyFactory::class)
            ->onlyMethods(['fromExtended'])
            ->disableOriginalConstructor()
            ->getMock();
        $hdFactory->expects($this->never())->method('fromExtended');

        $service = new BitcoinAddressService($hdFactory);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported Bitcoin address type: unknown');

        $service->generate_address_from_xPub('xpub_fake', 0, NetworkFactory::bitcoin(), 'unknown');
    }

    public function test_generate_p2pkh_and_p2sh_use_address_creator()
    {
        // Create a stub public key hash Buffer (20 bytes)
        $pubHash = Buffer::hex('0123456789abcdef0123456789abcdef01234567');

        // Mock HD objects: fromExtended() -> HierarchicalKey (hdKey)
        // account -> external chain -> exact child public key
        $hdFactory = $this->getMockBuilder(\BitWasp\Bitcoin\Key\Factory\HierarchicalKeyFactory::class)
            ->onlyMethods(['fromExtended'])
            ->disableOriginalConstructor()
            ->getMock();

        $hdKey = $this->getMockBuilder(\BitWasp\Bitcoin\Key\Deterministic\HierarchicalKey::class)
            ->disableOriginalConstructor()
            ->getMock();

        $derived = $this->getMockBuilder(\BitWasp\Bitcoin\Key\Deterministic\HierarchicalKey::class)
            ->disableOriginalConstructor()
            ->getMock();

        $publicKeyMock = $this->getMockBuilder(\BitWasp\Bitcoin\Crypto\EcAdapter\Key\PublicKeyInterface::class)
            ->onlyMethods(['getPubKeyHash'])
            ->getMockForAbstractClass();
        $publicKeyMock->method('getPubKeyHash')->willReturn($pubHash);

        $derived->method('getPublicKey')->willReturn($publicKeyMock);
        $hdKey->method('getDepth')->willReturn(3);
        $chain = $this->createMock(\BitWasp\Bitcoin\Key\Deterministic\HierarchicalKey::class);
        $hdKey->method('deriveChild')->with(0)->willReturn($chain);
        $chain->method('deriveChild')->willReturn($derived);
        $hdFactory->method('fromExtended')->willReturn($hdKey);

        // Mock AddressCreator to return Address objects with getAddress()
        $addressCreator1 = $this->getMockBuilder(\BitWasp\Bitcoin\Address\AddressCreator::class)
            ->onlyMethods(['fromOutputScript'])
            ->disableOriginalConstructor()
            ->getMock();

        $dummyBuffer = \BitWasp\Buffertools\Buffer::hex('00');
        $scriptStub = new class implements \BitWasp\Bitcoin\Script\ScriptInterface {
            public function getScriptHash(): \BitWasp\Buffertools\BufferInterface { return \BitWasp\Buffertools\Buffer::hex('00'); }
            public function getWitnessScriptHash(): \BitWasp\Buffertools\BufferInterface { return \BitWasp\Buffertools\Buffer::hex('00'); }
            public function getScriptParser(): \BitWasp\Bitcoin\Script\Parser\Parser { throw new \RuntimeException('not used'); }
            public function getOpcodes(): \BitWasp\Bitcoin\Script\Opcodes { throw new \RuntimeException('not used'); }
            public function isPushOnly(array & $ops = null): bool { return false; }
            public function isWitness(& $witness): bool { return false; }
            public function isP2SH(& $scriptHash): bool { return false; }
            public function countSigOps(bool $accurate = true): int { return 0; }
            public function countP2shSigOps(\BitWasp\Bitcoin\Script\ScriptInterface $scriptSig): int { return 0; }
            public function countWitnessSigOps(\BitWasp\Bitcoin\Script\ScriptInterface $scriptSig, \BitWasp\Bitcoin\Script\ScriptWitnessInterface $witness, int $flags): int { return 0; }
            public function equals(\BitWasp\Bitcoin\Script\ScriptInterface $script): bool { return false; }
            public function __toString(): string { return ''; }
            public function getBuffer(): \BitWasp\Buffertools\BufferInterface { return \BitWasp\Buffertools\Buffer::hex('00'); }
            public function getHex(): string { return '00'; }
            public function getBinary(): string { return ''; }
            public function getInt() { return 0; }
        };

        $addressObj = new class($dummyBuffer, $scriptStub) extends \BitWasp\Bitcoin\Address\Address {
            private $script;
            public function __construct($hash, $script) { parent::__construct($hash); $this->script = $script; }
            public function getAddress(?\BitWasp\Bitcoin\Network\NetworkInterface $network = null): string { return '1MockP2PKHAddress'; }
            public function getScriptPubKey(): \BitWasp\Bitcoin\Script\ScriptInterface { return $this->script; }
        };
        $addressCreator1->method('fromOutputScript')->willReturn($addressObj);

        // Create a partial mock of the service to stub out Base58 conversion
        $svc = $this->getMockBuilder(\PayCryptoMe\WooCommerce\BitcoinAddressService::class)
            ->onlyMethods(['convert_extended_pubkey_prefix'])
            ->setConstructorArgs([$hdFactory, $addressCreator1])
            ->getMock();
        $svc->method('convert_extended_pubkey_prefix')->willReturn('converted_xpub');

        $network = NetworkFactory::bitcoin();

        $addr = $svc->generate_address_from_xPub('xpub_fake', 5, $network, 'p2pkh');
        $this->assertEquals('1MockP2PKHAddress', $addr);

        // For p2sh, return different address
        $addressObj2 = new class($dummyBuffer, $scriptStub) extends \BitWasp\Bitcoin\Address\Address {
            private $script;
            public function __construct($hash, $script) { parent::__construct($hash); $this->script = $script; }
            public function getAddress(?\BitWasp\Bitcoin\Network\NetworkInterface $network = null): string { return '3MockP2SHAddress'; }
            public function getScriptPubKey(): \BitWasp\Bitcoin\Script\ScriptInterface { return $this->script; }
        };
        $addressCreator2 = $this->getMockBuilder(\BitWasp\Bitcoin\Address\AddressCreator::class)
            ->onlyMethods(['fromOutputScript'])
            ->disableOriginalConstructor()
            ->getMock();
        $addressCreator2->method('fromOutputScript')->willReturn($addressObj2);

        $svc2 = $this->getMockBuilder(\PayCryptoMe\WooCommerce\BitcoinAddressService::class)
            ->onlyMethods(['convert_extended_pubkey_prefix'])
            ->setConstructorArgs([$hdFactory, $addressCreator2])
            ->getMock();
        $svc2->method('convert_extended_pubkey_prefix')->willReturn('converted_ypub');

        $addr2 = $svc2->generate_address_from_xPub('ypub_fake', 7, $network, 'p2sh-p2wpkh');
        $this->assertEquals('3MockP2SHAddress', $addr2);
    }

    public function test_generate_p2wpkh_returns_bech32_prefix()
    {
        // similar setup but no AddressCreator needed because p2wpkh builds SegwitAddress
        $pubHash = Buffer::hex('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');

        $hdFactory = $this->getMockBuilder(\BitWasp\Bitcoin\Key\Factory\HierarchicalKeyFactory::class)
            ->onlyMethods(['fromExtended'])
            ->disableOriginalConstructor()
            ->getMock();

        $hdKey = $this->getMockBuilder(\BitWasp\Bitcoin\Key\Deterministic\HierarchicalKey::class)
            ->disableOriginalConstructor()
            ->getMock();

        $derived = $this->getMockBuilder(\BitWasp\Bitcoin\Key\Deterministic\HierarchicalKey::class)
            ->disableOriginalConstructor()
            ->getMock();

        $publicKeyMock = $this->getMockBuilder(\BitWasp\Bitcoin\Crypto\EcAdapter\Key\PublicKeyInterface::class)
            ->onlyMethods(['getPubKeyHash'])
            ->getMockForAbstractClass();
        $publicKeyMock->method('getPubKeyHash')->willReturn($pubHash);

        $derived->method('getPublicKey')->willReturn($publicKeyMock);
        $hdKey->method('getDepth')->willReturn(3);
        $chain = $this->createMock(\BitWasp\Bitcoin\Key\Deterministic\HierarchicalKey::class);
        $hdKey->method('deriveChild')->with(0)->willReturn($chain);
        $chain->method('deriveChild')->willReturn($derived);
        $hdFactory->method('fromExtended')->willReturn($hdKey);

        $svc = $this->getMockBuilder(\PayCryptoMe\WooCommerce\BitcoinAddressService::class)
            ->onlyMethods(['convert_extended_pubkey_prefix'])
            ->setConstructorArgs([$hdFactory, null])
            ->getMock();
        $svc->method('convert_extended_pubkey_prefix')->willReturn('converted_zpub');
        $network = NetworkFactory::bitcoin();

        $addr = $svc->generate_address_from_xPub('zpub_fake', 3, $network, null);
        $this->assertStringStartsWith('bc1', $addr);
    }

    /**
     * @dataProvider incompatible_extended_pubkey_depth_provider
     */
    public function test_generate_address_rejects_keys_that_are_not_account_level(int $depth): void
    {
        $hdFactory = $this->getMockBuilder(\BitWasp\Bitcoin\Key\Factory\HierarchicalKeyFactory::class)
            ->onlyMethods(['fromExtended'])
            ->disableOriginalConstructor()
            ->getMock();
        $hdKey = $this->getMockBuilder(\BitWasp\Bitcoin\Key\Deterministic\HierarchicalKey::class)
            ->disableOriginalConstructor()
            ->getMock();
        $hdKey->method('getDepth')->willReturn($depth);
        $hdKey->expects($this->never())->method('deriveChild');
        $hdFactory->method('fromExtended')->willReturn($hdKey);

        $service = $this->getMockBuilder(BitcoinAddressService::class)
            ->onlyMethods(['convert_extended_pubkey_prefix'])
            ->setConstructorArgs([$hdFactory])
            ->getMock();
        $service->method('convert_extended_pubkey_prefix')->willReturn('converted_xpub');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must be an account-level key at BIP32 depth 3');

        $service->generate_address_from_xPub('xpub_fake', 0, NetworkFactory::bitcoin());
    }

    public function incompatible_extended_pubkey_depth_provider(): array
    {
        return [
            'root/master public key' => [0],
            'purpose-level key' => [1],
            'coin-level key' => [2],
            'external-chain key' => [4],
        ];
    }
}
