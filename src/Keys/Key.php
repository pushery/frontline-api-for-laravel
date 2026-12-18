<?php

declare(strict_types=1);

namespace Pushery\FrontlineApi\Keys;

use DateTimeInterface;
use Pushery\FrontlineApi\Exceptions\InvalidSheetValue;
use Pushery\FrontlineApi\Support\SheetValue;
use SensitiveParameter;

/**
 * One key as a key sheet carries it.
 *
 * The sheet holds the public identifier inside the key and the fingerprint of the whole key, never
 * the key itself, so a source never hands the package a secret. A revoked key is not in the sheet
 * at all, and the gateway then treats it as unknown. An identifier or a fingerprint of the wrong
 * form is refused without its value, which may be the key itself where a source stored the key in
 * its place.
 */
final readonly class Key
{
    /**
     * The form of a key's public identifier, as the key sheet writes it.
     */
    private const string ID = '/\A[a-z0-9]{12}\z/';

    /**
     * The form of a key's fingerprint, as the key sheet writes it.
     */
    private const string FINGERPRINT = '/\Asha256:[0-9a-f]{64}\z/';

    /**
     * The form of the tenant a key acts for, as the key sheet writes it.
     */
    private const string TENANT = '/\A[A-Za-z0-9._-]{1,64}\z/';

    /**
     * The form of an ability a key carries, as the key sheet writes it.
     */
    private const string ABILITY = '/\A[a-z0-9][a-z0-9._:-]{0,63}\z/';

    /**
     * The public identifier inside the key.
     */
    public string $id;

    /**
     * `sha256:` and the SHA-256 of the whole key in lower-case hex.
     */
    public string $fingerprint;

    /**
     * The tenant the key acts for, or null when it acts for none.
     */
    public ?string $tenant;

    /**
     * The name of the key's tier.
     */
    public string $tier;

    /**
     * The abilities the key holds.
     *
     * @var list<string>
     */
    public array $abilities;

    /**
     * When the key stops being valid, as a sheet writes it: UTC, whole seconds and a `Z`.
     */
    public string $notAfter;

    /**
     * @param  string  $id  12 characters of a-z and 0-9
     * @param  string  $fingerprint  `sha256:` followed by 64 lower-case hex digits
     * @param  string|null  $tenant  up to 64 characters of A-Z, a-z, 0-9, `.`, `_` and `-`
     * @param  array<array-key, string>  $abilities  each ability once
     *
     * @throws InvalidSheetValue when a value is not of the form its field takes, or the abilities name one twice
     */
    public function __construct(
        #[SensitiveParameter] string $id,
        #[SensitiveParameter] string $fingerprint,
        ?string $tenant,
        string $tier,
        array $abilities,
        public KeyRules $rules,
        DateTimeInterface $notAfter,
    ) {
        $this->id = SheetValue::concealed('key id', $id, self::ID, '12 characters of a-z and 0-9');
        $this->fingerprint = SheetValue::concealed('key fingerprint', $fingerprint, self::FINGERPRINT, '"sha256:" followed by 64 lower-case hex digits');
        $this->tenant = $tenant === null ? null : SheetValue::matching('key tenant', $tenant, self::TENANT, '1 to 64 characters of A-Z, a-z, 0-9, ".", "_" and "-"');
        $this->tier = SheetValue::name('key tier', $tier);
        $this->abilities = array_map($this->ability(...), SheetValue::distinct('key abilities', $abilities));
        $this->notAfter = SheetValue::time('key not_after', $notAfter);
    }

    /**
     * The key as an entry of a key sheet's `keys`.
     *
     * @return array{id: string, fingerprint: string, tenant: string|null, tier: string, abilities: list<string>, rules: array{cidrs: list<string>|null, routes: list<string>|null}, not_after: string}
     */
    public function toSheet(): array
    {
        return [
            'id' => $this->id,
            'fingerprint' => $this->fingerprint,
            'tenant' => $this->tenant,
            'tier' => $this->tier,
            'abilities' => $this->abilities,
            'rules' => $this->rules->toSheet(),
            'not_after' => $this->notAfter,
        ];
    }

    private function ability(string $ability): string
    {
        return SheetValue::matching('key abilities', $ability, self::ABILITY, 'an ability of up to 64 characters of a-z, 0-9, ".", "_", ":" and "-" that starts with a letter or a digit');
    }
}
