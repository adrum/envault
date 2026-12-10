import { Head, setLayoutProps } from "@inertiajs/react";
import {
  Alert,
  Button,
  Checkbox,
  Group,
  List,
  Radio,
  Stack,
  Text,
} from "@mantine/core";
import { useState } from "react";

type Props = {
  client: { name: string };
  scopes: { id: string; description: string }[];
  /** True when the request implies write access, so narrowing it means something. */
  canReduceToReadOnly: boolean;
  /** The client asks to read variable values (the Envault CLI). */
  readsValues: boolean;
  /** It asks to read values but doesn't sign in on this computer, so it can't be approved. */
  valuesRefused: boolean;
  /** Where approve and cancel post: /oauth/authorize, or /oauth/device/authorize for the device flow. */
  action: string;
  /** The CLI asks for write access, offered as an opt-in checkbox. */
  canAllowWrites: boolean;
  /** The device flow's code, shown so the person can check it matches their terminal. */
  userCode: string | null;
  authToken: string;
  csrfToken: string;
};

/**
 * Consent screen for connecting an MCP client (Claude Code, Claude Desktop,
 * claude.ai) or the Envault CLI to the signed-in user's account.
 *
 * Both buttons are native form posts, not Inertia visits: Passport answers
 * with a redirect to the client's callback on another origin, which an XHR
 * cannot follow. The authorization code is single-use, so both buttons
 * disable on either submit to stop a double-click from failing the handshake.
 *
 * The device flow (`envault login`) uses the same screen, posting to
 * /oauth/device/authorize and showing the code to compare with the terminal.
 */
type WriteAccess = "read" | "propose" | "direct";

/** Shows a device code as the CLI prints it: WDJBMJHT → WDJB-MJHT. */
function formatUserCode(code: string): string {
  const plain = code.replace(/-/g, "").toUpperCase();

  return plain.length === 8 ? `${plain.slice(0, 4)}-${plain.slice(4)}` : plain;
}

export default function OauthAuthorize({
  client,
  scopes,
  canReduceToReadOnly,
  readsValues,
  valuesRefused,
  action,
  canAllowWrites,
  userCode,
  authToken,
  csrfToken,
}: Props) {
  const [submitting, setSubmitting] = useState<"approve" | "cancel" | null>(
    null,
  );
  const [readOnly, setReadOnly] = useState(false);
  const [writeAccess, setWriteAccess] = useState<WriteAccess>("read");

  setLayoutProps({
    title: `Connect ${client.name}`,
    description: `${client.name} wants to connect to Envault as you.`,
  });

  return (
    <>
      <Head title="Authorize access" />

      <Stack gap="lg">
        {userCode && (
          <div>
            <Text size="sm" fw={600} mb={4}>
              Check that your terminal shows this code:
            </Text>
            <Text ff="monospace" fz="xl" fw={700} style={{ letterSpacing: 2 }}>
              {formatUserCode(userCode)}
            </Text>
          </div>
        )}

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

        {valuesRefused ? (
          <Alert color="red" title="This connection can't be approved">
            It asks to read your variable values, which only the Envault CLI can
            do. If you didn't start this, cancel it.
          </Alert>
        ) : readsValues ? (
          <Alert color="orange" title="This gives access to secret values">
            It can read the values of every variable in every app you can see,
            to sync them to the computer you're signing in from. Only approve
            this if you just ran <code>envault login</code> yourself
            {userCode ? " and the code matches" : ""}.
          </Alert>
        ) : (
          <Text size="sm" c="dimmed">
            It can see every app you can see, and flag secrets for rotation as
            you. It can never read or change secret values. Only approve this if
            you started the connection yourself.
          </Text>
        )}

        {canAllowWrites && !valuesRefused && (
          <Radio.Group
            value={writeAccess}
            onChange={(value) => setWriteAccess(value as WriteAccess)}
            label="Changes"
            description="What this login may change in apps you can edit."
          >
            <Stack gap="xs" mt="xs">
              <Radio
                value="read"
                label="Read only"
                description="It can't change anything."
                disabled={submitting !== null}
              />
              <Radio
                value="propose"
                label="Propose changes"
                description="Changes wait on the Proposals page until someone approves them. Best for AI agents."
                disabled={submitting !== null}
              />
              <Radio
                value="direct"
                label="Make changes directly"
                description="Changes apply at once, except in environments that need approval."
                disabled={submitting !== null}
              />
            </Stack>
          </Radio.Group>
        )}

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
            action={action}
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
            action={action}
            onSubmit={() => setSubmitting("approve")}
          >
            <input type="hidden" name="_token" value={csrfToken} />
            <input type="hidden" name="auth_token" value={authToken} />
            {readOnly && (
              <input type="hidden" name="reduce_to_read_only" value="1" />
            )}
            {canAllowWrites && (
              <input type="hidden" name="write_access" value={writeAccess} />
            )}
            <Button
              type="submit"
              fullWidth
              disabled={submitting !== null || valuesRefused}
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
