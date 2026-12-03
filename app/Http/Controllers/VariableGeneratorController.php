<?php

namespace App\Http\Controllers;

use App\Models\Variable;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use App\Actions\Variables\GenerateAndSaveSecrets;

class VariableGeneratorController extends Controller
{
    /**
     * A fresh value for one variable, for the edit form to show before saving.
     * Key pairs span several variables, so they are saved directly instead.
     */
    public function generate(Variable $variable, GenerateAndSaveSecrets $secrets): JsonResponse
    {
        $this->authorize('update', $variable);

        $generator = $variable->environment ? $secrets->generatorFor($variable->environment, $variable->key) : null;

        abort_unless($generator !== null && $generator->canGenerate() && !$generator->savesDirectly(), 422, "Envault can't generate a value for {$variable->key} here.");

        return response()->json(['value' => $generator->generate()[$variable->key]]);
    }

    /**
     * Generate and save the variable's value server-side, including every key
     * of a pair.
     */
    public function store(Request $request, Variable $variable, GenerateAndSaveSecrets $secrets): RedirectResponse
    {
        $variable->loadMissing(['app', 'environment']);

        $this->authorize('createVariable', $variable->app);

        $generator = $variable->environment ? $secrets->generatorFor($variable->environment, $variable->key) : null;

        if ($generator === null || !$generator->canGenerate()) {
            return back()->withErrors(['value' => "Envault can't generate a value for {$variable->key}."]);
        }

        $saved = $secrets->handle($variable->environment, $variable->key, $request->user());

        $keys = collect($saved)->pluck('key')->join(', ', ' and ');
        toastSuccess("Generated and saved {$keys}.");

        return back();
    }
}
