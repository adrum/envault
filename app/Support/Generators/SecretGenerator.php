<?php

namespace App\Support\Generators;

use Closure;

/**
 * How Envault can produce a new value for a variable, or why it can't.
 *
 * - value:    Envault generates the value server-side in the key's format
 * - password: a human-style password; the web app offers length and symbol options
 * - pair:     a key pair saved as several variables at once (e.g. Passport's RSA keys)
 * - external: issued by another service, so it can't be generated here
 */
final class SecretGenerator
{
    /**
     * @param  'value'|'password'|'pair'|'external'  $type
     * @param  list<string>  $keys  every variable this generator writes, in order
     * @param  list<string>  $publicKeys  keys whose values are public and may be shown
     * @param  (Closure(): array<string, string>)|null  $generate
     */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly string $type,
        public readonly array $keys,
        public readonly ?Closure $generate = null,
        public readonly array $publicKeys = [],
        public readonly ?string $issuer = null,
        public readonly ?string $note = null,
    ) {}

    public function canGenerate(): bool
    {
        return $this->type !== 'external' && $this->generate !== null;
    }

    /**
     * Fresh values for every key this generator writes.
     *
     * @return array<string, string>
     */
    public function generate(): array
    {
        return ($this->generate)();
    }

    /**
     * Whether the value must be generated and saved on the server rather than
     * shown in a form first: key pairs write several variables, and APP_KEY
     * also moves the outgoing key into APP_PREVIOUS_KEYS.
     */
    public function savesDirectly(): bool
    {
        return $this->type === 'pair' || $this->id === 'laravel-app-key';
    }

    /**
     * What the browser and MCP clients need to know, without any value.
     *
     * @return array{id: string, label: string, type: string, keys: list<string>, issuer: string|null, note: string|null, saves_directly: bool}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'type' => $this->type,
            'keys' => $this->keys,
            'issuer' => $this->issuer,
            'note' => $this->note,
            'saves_directly' => $this->savesDirectly(),
        ];
    }
}
