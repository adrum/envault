import {
  DEFAULT_PASSWORD_OPTIONS,
  laravelAppKey,
  randomHex,
  randomPassword,
  secretKindFor,
  type PasswordOptions,
} from "@/lib/secret-generators";
import { faWandMagicSparkles } from "@fortawesome/free-solid-svg-icons";
import { FontAwesomeIcon } from "@fortawesome/react-fontawesome";
import {
  Button,
  Code,
  Group,
  Slider,
  Stack,
  Switch,
  Text,
} from "@mantine/core";
import { useState } from "react";

/**
 * Offers a way to produce a new value suited to the variable's key: Laravel's
 * APP_KEY format, a configurable password, or a random secret. For values a
 * provider issues (API keys, client secrets, DSNs) it says where the new one
 * has to come from instead.
 */
export function ValueGenerator({
  variableKey,
  onGenerate,
}: {
  variableKey: string;
  onGenerate: (value: string) => void;
}) {
  const kind = secretKindFor(variableKey);
  const [loading, setLoading] = useState(false);
  const [options, setOptions] = useState<PasswordOptions>(
    DEFAULT_PASSWORD_OPTIONS,
  );
  const [showOptions, setShowOptions] = useState(false);

  if (kind === null) {
    return null;
  }

  if (kind.kind === "external") {
    return (
      <Text size="xs" c="dimmed">
        {kind.issuer
          ? `Issued by ${kind.issuer}. Create a new one there, then paste it here.`
          : "Issued by the service it connects to, so it can't be generated here. Create a new one there, then paste it here."}
      </Text>
    );
  }

  const icon = <FontAwesomeIcon icon={faWandMagicSparkles} />;

  if (kind.kind === "app-key") {
    return (
      <Button
        size="xs"
        variant="default"
        leftSection={icon}
        loading={loading}
        onClick={async () => {
          setLoading(true);
          try {
            onGenerate(await laravelAppKey());
          } finally {
            setLoading(false);
          }
        }}
      >
        Generate APP_KEY
      </Button>
    );
  }

  if (kind.kind === "random") {
    return (
      <Group gap="xs">
        <Button
          size="xs"
          variant="default"
          leftSection={icon}
          onClick={() => onGenerate(randomHex())}
        >
          Generate secret
        </Button>
        <Text size="xs" c="dimmed">
          256-bit random hex, like <Code>openssl rand -hex 32</Code>
        </Text>
      </Group>
    );
  }

  const regenerate = (next: PasswordOptions) => {
    setOptions(next);
    onGenerate(randomPassword(next));
  };

  return (
    <Stack gap="xs" align="flex-start">
      <Button
        size="xs"
        variant="default"
        leftSection={icon}
        onClick={() => {
          setShowOptions(true);
          onGenerate(randomPassword(options));
        }}
      >
        {showOptions ? "Generate another" : "Generate password"}
      </Button>
      {showOptions && (
        <Stack
          gap="xs"
          className="w-full max-w-xs rounded-md border border-gray-200 p-3 dark:border-gray-700"
        >
          <div>
            <Group justify="space-between" mb={4}>
              <Text size="xs" fw={600} id="password-length-label">
                Length
              </Text>
              <Text size="xs" c="dimmed">
                {options.length} characters
              </Text>
            </Group>
            <Slider
              min={12}
              max={100}
              value={options.length}
              onChange={(length) => setOptions((o) => ({ ...o, length }))}
              onChangeEnd={(length) => regenerate({ ...options, length })}
              label={null}
              aria-labelledby="password-length-label"
            />
          </div>
          <Switch
            size="xs"
            label="Numbers"
            checked={options.numbers}
            onChange={(e) =>
              regenerate({ ...options, numbers: e.currentTarget.checked })
            }
          />
          <Switch
            size="xs"
            label="Symbols"
            description="Only ones that are safe in a .env file"
            checked={options.symbols}
            onChange={(e) =>
              regenerate({ ...options, symbols: e.currentTarget.checked })
            }
          />
        </Stack>
      )}
    </Stack>
  );
}
