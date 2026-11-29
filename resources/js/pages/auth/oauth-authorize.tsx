import { Head, setLayoutProps } from "@inertiajs/react";
import { Button, Checkbox, Group, List, Stack, Text } from "@mantine/core";
import { useState } from "react";

type Props = {
  client: { name: string };
  scopes: { id: string; description: string }[];
  /** True when the request implies write access, so narrowing it means something. */
  canReduceToReadOnly: boolean;
  authToken: string;
  csrfToken: string;
};

/**
 * Consent screen for connecting an MCP client (Claude Code, Claude Desktop,
 * claude.ai) to the signed-in user's account.
 *
 * Both buttons are native form posts, not Inertia visits: Passport answers
 * with a redirect to the client's callback on another origin, which an XHR
 * cannot follow. The authorization code is single-use, so both buttons
 * disable on either submit to stop a double-click from failing the handshake.
 */
export default function OauthAuthorize({
  client,
  scopes,
  canReduceToReadOnly,
  authToken,
  csrfToken,
}: Props) {
  const [submitting, setSubmitting] = useState<"approve" | "cancel" | null>(
    null,
  );
  const [readOnly, setReadOnly] = useState(false);

  setLayoutProps({
    title: `Connect ${client.name}`,
    description: `${client.name} wants to connect to Envault as you.`,
  });

  return (
    <>
      <Head title="Authorize access" />

      <Stack gap="lg">
        {scopes.length > 0 && (
          <div>
            <Text size="sm" fw={600} mb="xs">
              It will be able to:
            </Text>
            <List size="sm" c="dimmed">
              {scopes.map((scope) => (
                <List.Item key={scope.id}>{scope.description}</List.Item>
              ))}
            </List>
          </div>
        )}

        <Text size="sm" c="dimmed">
          It can see every app you can see, and flag secrets for rotation as
          you. It can never read or change secret values. Only approve this if
          you started the connection yourself.
        </Text>

        {canReduceToReadOnly && (
          <Checkbox
            checked={readOnly}
            onChange={(event) => setReadOnly(event.currentTarget.checked)}
            disabled={submitting !== null}
            label="Only allow read access"
            description="It can look up apps, keys and rotation flags, but cannot flag anything."
          />
        )}

        <Group grow>
          <form
            method="POST"
            action="/oauth/authorize"
            onSubmit={() => setSubmitting("cancel")}
          >
            <input type="hidden" name="_token" value={csrfToken} />
            <input type="hidden" name="_method" value="DELETE" />
            <input type="hidden" name="auth_token" value={authToken} />
            <Button
              type="submit"
              variant="default"
              fullWidth
              disabled={submitting !== null}
              loading={submitting === "cancel"}
            >
              Cancel
            </Button>
          </form>

          <form
            method="POST"
            action="/oauth/authorize"
            onSubmit={() => setSubmitting("approve")}
          >
            <input type="hidden" name="_token" value={csrfToken} />
            <input type="hidden" name="auth_token" value={authToken} />
            {readOnly && (
              <input type="hidden" name="reduce_to_read_only" value="1" />
            )}
            <Button
              type="submit"
              fullWidth
              disabled={submitting !== null}
              loading={submitting === "approve"}
            >
              {readOnly ? "Approve read-only" : "Approve"}
            </Button>
          </form>
        </Group>
      </Stack>
    </>
  );
}
