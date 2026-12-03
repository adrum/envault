import {
  DEFAULT_PASSWORD_OPTIONS,
  randomPassword,
  type PasswordOptions,
} from "@/lib/secret-generators";
import {
  generate as generateValue,
  store as generateAndSave,
} from "@/wayfinder/actions/App/Http/Controllers/VariableGeneratorController";
import { faWandMagicSparkles } from "@fortawesome/free-solid-svg-icons";
import { FontAwesomeIcon } from "@fortawesome/react-fontawesome";
import { router } from "@inertiajs/react";
import {
  Alert,
  Button,
  Code,
  Group,
  Slider,
  Stack,
  Switch,
  Text,
} from "@mantine/core";
import { useState } from "react";

/** How Envault can produce a new value for a variable, as the server classifies it. */
export type GeneratorDescriptor = {
  id: string;
  label: string;
  type: "value" | "password" | "pair" | "external";
  keys: string[];
  issuer: string | null;
  note: string | null;
  saves_directly: boolean;
};

function xsrfToken(): string {
  return decodeURIComponent(
    document.cookie
      .split("; ")
      .find((c) => c.startsWith("XSRF-TOKEN="))
      ?.split("=")[1] ?? "",
  );
}

/**
 * Offers the right way to produce a new value for a variable: a password
 * with options, a server-generated value in the key's format, a key pair
 * (or APP_KEY) generated and saved on the server, or, for credentials another
 * service issues, a note saying where the new one has to come from.
 */
export function ValueGenerator({
  generator,
  variableId,
  onGenerate,
  onSaved,
}: {
  generator: GeneratorDescriptor | null;
  variableId: number;
  onGenerate: (value: string) => void;
  onSaved?: () => void;
}) {
  const [loading, setLoading] = useState(false);
  const [confirming, setConfirming] = useState(false);
  const [options, setOptions] = useState<PasswordOptions>(
    DEFAULT_PASSWORD_OPTIONS,
  );
  const [showOptions, setShowOptions] = useState(false);

  if (generator === null) {
    return null;
  }

  if (generator.type === "external") {
    return (
      <Text size="xs" c="dimmed">
        {generator.issuer
          ? `Issued by ${generator.issuer}. Create a new one there, then paste it here.`
          : "Issued by the service it connects to, so it can't be generated here. Create a new one there, then paste it here."}
      </Text>
    );
  }

  const icon = <FontAwesomeIcon icon={faWandMagicSparkles} />;

  if (generator.saves_directly) {
    const otherKeys = generator.keys.length > 1;

    return confirming ? (
      <Alert color="orange" p="sm" className="w-full">
        <Stack gap="xs">
          <Text size="sm">
            Envault will generate and save{" "}
            {generator.keys.map((key, index) => (
              <span key={key}>
                {index > 0 &&
                  (index === generator.keys.length - 1 ? " and " : ", ")}
                <Code>{key}</Code>
              </span>
            ))}{" "}
            now, as new versions you can roll back.
          </Text>
          {generator.note && (
            <Text size="xs" c="dimmed">
              {generator.note}
            </Text>
          )}
          <Group gap="xs">
            <Button
              size="xs"
              color="orange"
              loading={loading}
              onClick={() =>
                router.post(
                  generateAndSave(variableId).url,
                  {},
                  {
                    preserveScroll: true,
                    onStart: () => setLoading(true),
                    onFinish: () => setLoading(false),
                    onSuccess: () => {
                      setConfirming(false);
                      onSaved?.();
                    },
                  },
                )
              }
            >
              {otherKeys ? "Generate and save both" : "Generate and save"}
            </Button>
            <Button
              size="xs"
              variant="default"
              onClick={() => setConfirming(false)}
            >
              Cancel
            </Button>
          </Group>
        </Stack>
      </Alert>
    ) : (
      <Button
        size="xs"
        variant="default"
        leftSection={icon}
        onClick={() => setConfirming(true)}
      >
        {generator.label}
      </Button>
    );
  }

  if (generator.type === "value") {
    return (
      <Stack gap={4} align="flex-start">
        <Button
          size="xs"
          variant="default"
          leftSection={icon}
          loading={loading}
          onClick={async () => {
            setLoading(true);
            try {
              const response = await fetch(generateValue(variableId).url, {
                method: "POST",
                credentials: "same-origin",
                headers: {
                  Accept: "application/json",
                  "X-XSRF-TOKEN": xsrfToken(),
                },
              });
              const data = (await response.json()) as { value: string };
              onGenerate(data.value);
            } finally {
              setLoading(false);
            }
          }}
        >
          {generator.label}
        </Button>
        {generator.note && (
          <Text size="xs" c="dimmed">
            {generator.note}
          </Text>
        )}
      </Stack>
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
