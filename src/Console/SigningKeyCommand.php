<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use InvalidArgumentException;
use Pushery\FrontlineApi\Signing\SigningKey;
use Pushery\FrontlineApi\Signing\SigningKeys;
use Pushery\FrontlineApi\Support\ReadsSwitches;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Makes the Ed25519 key the sheets are signed with, and shows the public keys the gateways need.
 *
 * A new key is printed once, the secret half as the settings the application reads and the public
 * half as the gateways read it, and kept nowhere else. With `--next` it is the next key of a change,
 * with the steps that follow, under a label other than the current key's. `--show` prints the public
 * halves of the keys the application signs with, never a secret half.
 */
#[AsCommand(name: 'frontline:signing-key')]
final class SigningKeyCommand extends Command
{
    use ReadsSwitches;

    /**
     * The steps of a change of the signing key, after the new key is made with `--next`.
     */
    private const array STEPS = [
        'The change, step by step:',
        '1. Give every gateway the public half as its next key: FRONTLINE_SHEET_KEYS holds the current key and this one, separated by a comma. It is done when every gateway runs with both.',
        '2. Set the two NEXT settings above in the application and run php artisan frontline:publish --force. Every sheet now carries a signature by each key.',
        '3. Move the new key into FRONTLINE_API_SIGNING_KEY and FRONTLINE_API_SIGNING_KEY_ID, remove the two NEXT settings, and run php artisan frontline:publish --force again. Every sheet now carries the new signature alone.',
        '4. Remove the old key from FRONTLINE_SHEET_KEYS on every gateway; php artisan frontline:signing-key --show prints what it holds then.',
    ];

    /**
     * @var string
     */
    protected $signature = 'frontline:signing-key
        {label? : The label of the new key, such as 2026-11}
        {--next : Make the next key of a change, and print its steps}
        {--show : Print the public keys every gateway holds for the keys the application signs with, and make no key}';

    /**
     * @var string
     */
    protected $description = 'Make the Ed25519 key the sheets are signed with, or show the public keys the gateways need';

    public function handle(Repository $config): int
    {
        if ($this->option('show') === true) {
            if ($this->argument('label') !== null || $this->option('next') === true) {
                $this->error('--show prints the public keys every gateway holds and makes no key, so it takes neither a label nor --next.');

                return self::FAILURE;
            }

            return $this->show($config);
        }

        $label = $this->argument('label');

        if (! is_string($label) || preg_match(SigningKey::LABEL, $label) !== 1) {
            $this->error('Name the new key with a label of 1 to 63 lower-case letters, digits, dots and hyphens that starts with a letter or a digit, such as 2026-11.');

            return self::FAILURE;
        }

        if ($this->option('next') === true && $config->get('frontline-api.signing.key_id') === $label) {
            $this->error(OutputFormatter::escape('The current key is labeled '.$label.' already, and the gateway refuses an envelope that carries two signatures under one label. Name the next key with a label of its own.'));

            return self::FAILURE;
        }

        $setting = $this->option('next') === true ? 'FRONTLINE_API_SIGNING_NEXT_KEY' : 'FRONTLINE_API_SIGNING_KEY';
        $pair = sodium_crypto_sign_keypair();
        $secret = base64_encode(sodium_crypto_sign_secretkey($pair));
        $public = base64_encode(sodium_crypto_sign_publickey($pair));
        sodium_memzero($pair);

        $this->line('The secret half, for the environment of the application, such as its secret manager:');
        $this->newLine();
        $this->line($setting.'='.$secret);
        $this->line($setting.'_ID='.$label);
        $this->newLine();
        $this->line('The public half, for FRONTLINE_SHEET_KEYS on every gateway, as label:key:');
        $this->newLine();
        $this->line($label.':'.$public);
        sodium_memzero($secret);

        if ($this->option('next') === true) {
            $this->newLine();

            foreach (self::STEPS as $step) {
                $this->line($step);
            }
        }

        return self::SUCCESS;
    }

    private function show(Repository $config): int
    {
        try {
            [$current, $next] = SigningKeys::fromConfig($config);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $this->error(OutputFormatter::escape($exception->getMessage()));

            return self::FAILURE;
        }

        $keys = $next instanceof SigningKey ? [$current, $next] : [$current];

        $this->line('Every gateway holds in FRONTLINE_SHEET_KEYS:');
        $this->newLine();
        $this->line(implode(',', array_map(static fn (SigningKey $key): string => $key->keyId.':'.base64_encode($key->publicKey()), $keys)));

        return self::SUCCESS;
    }
}
