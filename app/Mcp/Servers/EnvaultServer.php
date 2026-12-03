<?php

namespace App\Mcp\Servers;

use Laravel\Mcp\Server;
use App\Mcp\Methods\CallTool;
use App\Mcp\Tools\ListAppsTool;
use App\Mcp\Tools\GetStartedTool;
use App\Mcp\Tools\MatchSecretTool;
use App\Mcp\Tools\ListVariablesTool;
use App\Mcp\Prompts\FoundASecretPrompt;
use Laravel\Mcp\Server\Attributes\Icon;
use Laravel\Mcp\Server\Attributes\Name;
use App\Mcp\Tools\ApplyRotationFlagsTool;
use Laravel\Mcp\Server\Attributes\Version;
use App\Mcp\Tools\ListRotationRequestsTool;
use App\Mcp\Tools\ProposeRotationFlagsTool;
use Laravel\Mcp\Server\Contracts\Transport;
use App\Mcp\Tools\ApplySecretGenerationTool;
use App\Mcp\Tools\ProposeSecretGenerationTool;
use Laravel\Mcp\Server\Attributes\Instructions;

#[Name('Envault')]
#[Version('1.0.0')]
#[Icon('/mcp-icon.png', mimeType: 'image/png', sizes: ['256x256'])]
#[Instructions('Envault stores environment variables; this server tracks which secrets need rotating. It never returns or accepts secret values. Start at get-started-tool. When you find an exposed secret, follow found-a-secret-prompt: hash the value locally (printf \'%s\' "$VALUE" | shasum -a 256), look it up with match-secret-tool, then flag it in two calls: propose-rotation-flags-tool returns what would be flagged and a generation_id and writes nothing; show it to the person, get an explicit yes, then call apply-rotation-flags-tool with the generation_id. To replace a secret Envault can create itself (APP_KEY, passwords, JWT secrets, Passport or VAPID key pairs), use propose-secret-generation-tool then apply-secret-generation-tool: Envault generates and saves the value, and it is never shown to you. Browse with list-apps-tool, list-variables-tool and list-rotation-requests-tool.')]
class EnvaultServer extends Server
{
    public function __construct(Transport $transport)
    {
        parent::__construct($transport);

        $this->methods['tools/call'] = CallTool::class;
    }

    protected array $tools = [
        GetStartedTool::class,
        ListAppsTool::class,
        ListVariablesTool::class,
        MatchSecretTool::class,
        ListRotationRequestsTool::class,
        ProposeRotationFlagsTool::class,
        ApplyRotationFlagsTool::class,
        ProposeSecretGenerationTool::class,
        ApplySecretGenerationTool::class,
    ];

    protected array $prompts = [
        FoundASecretPrompt::class,
    ];

    protected array $resources = [];
}
