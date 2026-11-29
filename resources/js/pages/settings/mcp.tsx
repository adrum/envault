import Heading from "@/components/heading";
import { faCheck, faCopy } from "@fortawesome/free-solid-svg-icons";
import { FontAwesomeIcon } from "@fortawesome/react-fontawesome";
import { Head, router } from "@inertiajs/react";
import {
  ActionIcon,
  Badge,
  Button,
  Code,
  CopyButton,
  Group,
  List,
  Modal,
  Text,
  Tooltip,
} from "@mantine/core";
import { useState } from "react";

type Connection = {
  client_id: string;
  name: string;
  scopes: string[];
  connected_at: string | null;
  last_refreshed_at: string | null;
};

function CopyField({ value, wrap = false }: { value: string; wrap?: boolean }) {
  return (
    <Group gap="xs" wrap="nowrap">
      <Code
        block
        className={`flex-1 text-xs ${wrap ? "whitespace-pre-wrap" : "overflow-x-auto"}`}
      >
        {value}
      </Code>
      <CopyButton value={value}>
        {({ copied, copy }) => (
          <Tooltip label={copied ? "Copied" : "Copy"}>
            <ActionIcon
              variant="subtle"
              color={copied ? "teal" : "gray"}
              onClick={copy}
              aria-label="Copy"
            >
              <FontAwesomeIcon icon={copied ? faCheck : faCopy} />
            </ActionIcon>
          </Tooltip>
        )}
      </CopyButton>
    </Group>
  );
}

function scopeLabel(scopes: string[]): string {
  return scopes.includes("mcp:use") || scopes.includes("mcp:write")
    ? "Read and flag"
    : "Read only";
}

export default function McpSettings({
  mcpUrl,
  connections,
}: {
  mcpUrl: string;
  connections: Connection[];
}) {
  const [revoking, setRevoking] = useState<Connection | null>(null);

  const revoke = () => {
    if (!revoking) return;
    router.delete(`/settings/mcp/${revoking.client_id}`, {
      preserveScroll: true,
      onSuccess: () => setRevoking(null),
    });
  };

  return (
    <>
      <Head title="MCP" />

      <div className="space-y-8">
        <Heading
          variant="small"
          title="MCP server"
          description="Connect an AI agent so it can look up apps and flag exposed secrets for rotation. It never sees or changes secret values."
        />

        <section className="space-y-3">
          <Text fw={600} size="sm">
            Server URL
          </Text>
          <CopyField value={mcpUrl} />
        </section>

        <section className="space-y-3">
          <Text fw={600} size="sm">
            Claude Code
          </Text>
          <List type="ordered" size="sm" spacing="xs">
            <List.Item>
              Add the server:
              <div className="mt-2">
                <CopyField
                  value={`claude mcp add --transport http envault ${mcpUrl}`}
                />
              </div>
            </List.Item>
            <List.Item>
              Run <Code>/mcp</Code> in Claude Code, choose envault and sign in
              when the browser opens.
            </List.Item>
          </List>
          <Text size="xs" c="dimmed">
            Don't add an Authorization header. Envault only accepts connections
            approved through the browser.
          </Text>
        </section>

        <section className="space-y-3">
          <Text fw={600} size="sm">
            Claude Desktop and claude.ai
          </Text>
          <List type="ordered" size="sm" spacing="xs">
            <List.Item>
              Open Settings → Connectors → Add custom connector.
            </List.Item>
            <List.Item>Paste the server URL above.</List.Item>
            <List.Item>
              Choose <b>No client ID, register automatically</b>. Leave the
              advanced settings alone.
            </List.Item>
            <List.Item>Connect, then approve in the browser.</List.Item>
          </List>
        </section>

        <section className="space-y-3">
          <Text fw={600} size="sm">
            Other MCP clients
          </Text>
          <Text size="sm">
            Any client that supports remote MCP servers over HTTP with OAuth
            works the same way: add the server URL, let it register itself, then
            approve the connection in the browser.
          </Text>
        </section>

        <section className="space-y-3">
          <Text fw={600} size="sm">
            Agent instructions
          </Text>
          <Text size="sm" c="dimmed">
            Add this line to your CLAUDE.md or AGENTS.md so your agent flags
            exposed secrets here on its own:
          </Text>
          <CopyField
            wrap
            value="When you find an exposed secret, follow the envault MCP's found-a-secret-prompt: hash it locally, never paste the value."
          />
        </section>

        <section className="space-y-3">
          <Text fw={600} size="sm">
            Connections
          </Text>
          {connections.length > 0 ? (
            <div className="overflow-hidden rounded-md border border-border">
              <ul>
                {connections.map((connection, index) => (
                  <li
                    key={connection.client_id}
                    className={`flex items-center justify-between gap-4 px-4 py-3 ${index > 0 ? "border-t border-border" : ""}`}
                  >
                    <div className="min-w-0">
                      <Group gap="xs">
                        <Text size="sm" fw={500}>
                          {connection.name}
                        </Text>
                        <Badge size="xs" variant="light" color="gray">
                          {scopeLabel(connection.scopes)}
                        </Badge>
                      </Group>
                      {connection.connected_at && (
                        <Text size="xs" c="dimmed">
                          Connected{" "}
                          {new Date(
                            connection.connected_at,
                          ).toLocaleDateString()}
                        </Text>
                      )}
                    </div>
                    <Button
                      size="xs"
                      variant="subtle"
                      color="red"
                      onClick={() => setRevoking(connection)}
                    >
                      Revoke
                    </Button>
                  </li>
                ))}
              </ul>
            </div>
          ) : (
            <Text size="sm" c="dimmed">
              Nothing is connected yet.
            </Text>
          )}
        </section>
      </div>

      <Modal
        opened={revoking !== null}
        onClose={() => setRevoking(null)}
        title={`Revoke ${revoking?.name ?? ""}?`}
      >
        <Text size="sm" mb="lg">
          It loses access immediately. To use it again, connect it from Claude
          and approve it in the browser.
        </Text>
        <Group justify="flex-end">
          <Button variant="default" onClick={() => setRevoking(null)}>
            Cancel
          </Button>
          <Button color="red" onClick={revoke}>
            Revoke
          </Button>
        </Group>
      </Modal>
    </>
  );
}

McpSettings.layout = {
  breadcrumbs: [{ title: "MCP", href: "/settings/mcp" }],
};
