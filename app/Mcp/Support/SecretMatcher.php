<?php

namespace App\Mcp\Support;

use App\Models\Variable;
use App\Models\VariableVersion;
use App\Support\Rotation\SecretFingerprint;

/**
 * Finds which visible variables a leaked value (given as a SHA-256 digest)
 * belongs to, and whether it is still each variable's live value.
 */
class SecretMatcher
{
    public function __construct(private SecretFingerprint $fingerprints) {}

    /**
     * @param  list<string>  $digests  lowercase hex SHA-256 digests
     * @return array<string, list<array{variable: Variable, is_current: bool}>> keyed by digest
     */
    public function match(VaultAccess $access, array $digests): array
    {
        $digestByFingerprint = [];

        foreach ($digests as $digest) {
            $digestByFingerprint[$this->fingerprints->forDigest($digest)] = strtolower($digest);
        }

        $versions = VariableVersion::query()
            ->whereIn('fingerprint', array_keys($digestByFingerprint))
            ->whereIn('variable_id', $access->variables()->select('variables.id'))
            ->get(['id', 'variable_id', 'fingerprint']);

        $variables = Variable::query()
            ->whereKey($versions->pluck('variable_id')->unique()->all())
            ->with(['app', 'environment', 'openRotationRequest.requester'])
            ->get()
            ->keyBy('id');

        $latestVersionIds = VariableVersion::query()
            ->whereIn('variable_id', $variables->keys()->all())
            ->selectRaw('variable_id, max(id) as latest_id')
            ->groupBy('variable_id')
            ->pluck('latest_id', 'variable_id');

        $matches = array_fill_keys(array_values($digestByFingerprint), []);
        $seen = [];

        foreach ($versions->sortByDesc('id') as $version) {
            $digest = $digestByFingerprint[$version->fingerprint];
            $variable = $variables->get($version->variable_id);

            if ($variable === null || isset($seen[$digest][$variable->id])) {
                continue;
            }

            $seen[$digest][$variable->id] = true;
            $matches[$digest][] = [
                'variable' => $variable,
                'is_current' => (int) $latestVersionIds->get($variable->id) === $version->id,
            ];
        }

        return $matches;
    }
}
