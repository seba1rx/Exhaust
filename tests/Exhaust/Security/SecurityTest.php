<?php

declare(strict_types=1);

namespace tests\Exhaust\Security;

use Exhaust\Security\Casts\Encrypted;
use Exhaust\Security\Casts\EncryptedArray;
use Exhaust\Security\Crypt;
use Exhaust\Security\DecryptException;
use Exhaust\Security\HidesEncryptedAttributes;
use Exhaust\Security\Redactor;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\TestCase;

final class SecretModel extends Model
{
    use HidesEncryptedAttributes;

    protected $guarded = [];
    protected $hidden = ['internal'];
    protected $casts = ['client_secret' => Encrypted::class, 'tokens' => EncryptedArray::class];
}

final class SecurityTest extends TestCase
{
    private string $k1;
    private string $k2;

    protected function setUp(): void
    {
        $this->k1 = Crypt::generateKey();
        $this->k2 = Crypt::generateKey();
        Crypt::setKeys(['k1' => $this->k1], 'k1');
    }

    protected function tearDown(): void
    {
        Crypt::reset();
        putenv('APP_KEY');
        putenv('APP_KEYS_OLD');
    }

    public function test_round_trip_of_strings_and_values(): void
    {
        $cipher = Crypt::encryptString('s3cr3t');
        $this->assertStringStartsWith('ex1.k1.', $cipher);
        $this->assertTrue(Crypt::isEncrypted($cipher));
        $this->assertSame('s3cr3t', Crypt::decryptString($cipher));
        $this->assertNotSame($cipher, Crypt::encryptString('s3cr3t'), 'random IV per encryption');

        $this->assertSame(['a' => 1, 'b' => [true, null]], Crypt::decrypt(Crypt::encrypt(['a' => 1, 'b' => [true, null]])));
        $this->assertFalse(Crypt::decrypt(Crypt::encrypt(false)));
    }

    public function test_tampering_is_detected(): void
    {
        $parts = explode('.', Crypt::encryptString('hello'));
        $raw = base64_decode(strtr($parts[4], '-_', '+/'));
        $raw[0] = chr(ord($raw[0]) ^ 0x01);
        $parts[4] = rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        $this->expectException(DecryptException::class);
        Crypt::decryptString(implode('.', $parts));
    }

    public function test_key_id_is_authenticated(): void
    {
        Crypt::setKeys(['k1' => $this->k1, 'k2' => $this->k1], 'k1');
        $parts = explode('.', Crypt::encryptString('hello'));
        $parts[1] = 'k2'; // same key bytes, different id: must not verify
        $this->expectException(DecryptException::class);
        Crypt::decryptString(implode('.', $parts));
    }

    public function test_rotation_keeps_old_ciphertexts_readable(): void
    {
        $old = Crypt::encryptString('legacy');
        Crypt::setKeys(['k2' => $this->k2, 'k1' => $this->k1], 'k2');

        $this->assertSame('legacy', Crypt::decryptString($old));
        $this->assertStringStartsWith('ex1.k2.', Crypt::encryptString('new'));

        Crypt::setKeys(['k2' => $this->k2], 'k2');
        $this->expectException(DecryptException::class);
        Crypt::decryptString($old);
    }

    public function test_load_from_env(): void
    {
        Crypt::reset();
        putenv('APP_KEY=k2:' . $this->k2);
        putenv('APP_KEYS_OLD=k1:' . $this->k1);

        $this->assertSame('k2', Crypt::currentKeyId());
        Crypt::setKeys(['k1' => $this->k1], 'k1');
        $legacy = Crypt::encryptString('x');
        Crypt::reset();
        $this->assertSame('x', Crypt::decryptString($legacy));
    }

    public function test_invalid_keys_and_payloads(): void
    {
        try {
            Crypt::setKeys(['a' => 'base64:' . base64_encode('short')], 'a');
            $this->fail('short key accepted');
        } catch (\InvalidArgumentException) {
        }
        $this->expectException(DecryptException::class);
        Crypt::decryptString('not-encrypted');
    }

    public function test_missing_app_key(): void
    {
        Crypt::reset();
        putenv('APP_KEY');
        unset($_ENV['APP_KEY'], $_SERVER['APP_KEY']);
        $this->expectException(\RuntimeException::class);
        Crypt::encryptString('x');
    }

    public function test_eloquent_casts_and_hidden(): void
    {
        $model = new SecretModel(['client_secret' => 'abc', 'tokens' => ['access' => 't'], 'name' => 'Uber', 'internal' => 1]);

        $raw = $model->getAttributes();
        $this->assertTrue(Crypt::isEncrypted($raw['client_secret']));
        $this->assertTrue(Crypt::isEncrypted($raw['tokens']));
        $this->assertSame('abc', $model->client_secret);
        $this->assertSame(['access' => 't'], $model->tokens);

        $this->assertSame(['name' => 'Uber'], $model->toArray());
    }

    public function test_redactor(): void
    {
        $data = [
            'user' => 'ana',
            'client_secret' => 'x',
            'Authorization' => 'Bearer y',
            'nested' => ['access_token' => 'z', 'ok' => 1, 'list' => [['password' => 'p']]],
        ];
        $this->assertSame([
            'user' => 'ana',
            'client_secret' => Redactor::MASK,
            'Authorization' => Redactor::MASK,
            'nested' => ['access_token' => Redactor::MASK, 'ok' => 1, 'list' => [['password' => Redactor::MASK]]],
        ], Redactor::redact($data));

        $this->assertSame('{"a":1,"refresh_token":"[REDACTED]"}', Redactor::redactBody('{"a":1,"refresh_token":"r"}'));
        $this->assertSame('grant_type=client_credentials&client_secret=%5BREDACTED%5D', Redactor::redactBody('grant_type=client_credentials&client_secret=sec'));
        $this->assertSame('plain text', Redactor::redactBody('plain text'));

        Redactor::addPatterns('rut');
        $this->assertTrue(Redactor::isSensitive('cliente_rut'));
    }
}
