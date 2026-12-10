<?php

namespace Tests\Feature\Company;

/** S-371.A: company:transfer-key makes the receiving server's key pair, keeps it, rotates it and forgets it. */
class ConfigTransferKeyTest extends ConfigTransferTestCase
{
    public function test_S_371_A_creates_the_pair_once_and_prints_only_the_public_key(): void
    {
        [$code, $out] = $this->run371('company:transfer-key');
        $this->assertSame(0, $code, $out);
        $public = $this->publicKeyFrom($out);
        $this->assertMatchesRegularExpression('/^Fingerprint: [0-9a-f]{16}$/m', $out);

        $pair = base64_decode(trim((string) file_get_contents($this->folder() . '/keypair')), true);
        $this->assertSame(SODIUM_CRYPTO_BOX_KEYPAIRBYTES, strlen($pair));
        $this->assertSame(base64_decode($public), sodium_crypto_box_publickey($pair));
        $secret = sodium_crypto_box_secretkey($pair);
        foreach ([base64_encode($secret), bin2hex($secret), base64_encode($pair)] as $form) {
            $this->assertStringNotContainsString($form, $out, 'the private key is never printed');
        }
        $this->assertSame($public, trim((string) file_get_contents($this->folder() . '/public.key')));
    }

    public function test_S_371_A_a_second_run_keeps_the_pair_and_prints_the_same_public_key(): void
    {
        $first = $this->publicKeyFrom($this->run371('company:transfer-key')[1]);
        $pair = file_get_contents($this->folder() . '/keypair');

        [$code, $out] = $this->run371('company:transfer-key');
        $this->assertSame(0, $code);
        $this->assertSame($first, $this->publicKeyFrom($out));
        $this->assertStringContainsString('kept', $out);
        $this->assertSame($pair, file_get_contents($this->folder() . '/keypair'), 'never overwritten without --rotate');
    }

    public function test_S_371_A_rotate_makes_a_new_pair(): void
    {
        $first = $this->publicKeyFrom($this->run371('company:transfer-key')[1]);
        [$code, $out] = $this->run371('company:transfer-key', ['--rotate' => true]);
        $this->assertSame(0, $code);
        $this->assertNotSame($first, $this->publicKeyFrom($out));
    }

    public function test_S_371_A_forget_deletes_the_pair_and_every_bundle(): void
    {
        $this->run371('company:transfer-key');
        file_put_contents($this->folder() . '/likha-config.bundle', 'ciphertext');

        [$code, $out] = $this->run371('company:transfer-key', ['--forget' => true]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Deleted 3 files', $out);
        $this->assertDirectoryDoesNotExist($this->folder());

        [$code, $out] = $this->run371('company:transfer-key', ['--forget' => true]);
        $this->assertSame(0, $code, 'nothing left to forget is fine');
        $this->assertStringContainsString('Deleted 0 files', $out);
    }

    public function test_S_371_A_rotate_and_forget_together_are_refused(): void
    {
        $this->assertSame(1, $this->run371('company:transfer-key', ['--rotate' => true, '--forget' => true])[0]);
        $this->assertDirectoryDoesNotExist($this->folder());
    }

    public function test_S_371_A_the_private_key_file_is_mode_600_in_a_700_folder(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') $this->markTestSkipped('file modes are not kept on Windows');
        $this->run371('company:transfer-key');
        clearstatcache();
        $this->assertSame('600', substr(sprintf('%o', fileperms($this->folder() . '/keypair')), -3));
        $this->assertSame('700', substr(sprintf('%o', fileperms($this->folder())), -3));
    }
}
