import { Head, setLayoutProps, usePage } from "@inertiajs/react";
import { Alert, Button, Stack, Text, TextInput } from "@mantine/core";
import { useState } from "react";

type Props = {
  userCode: string | null;
  /** Set by Passport after the person approves or denies a code. */
  status: "authorization-approved" | "authorization-denied" | null;
};

/**
 * Where `envault login` sends people: they type the code the CLI shows, then
 * approve it on the consent screen. The CLI polls until they do.
 *
 * The form is a native GET, not an Inertia visit, so Passport's redirect to
 * the consent screen (or to log in first) is followed like any page load.
 */
export default function OauthDevice({ userCode, status }: Props) {
  const { errors } = usePage<{ errors: Record<string, string> }>().props;
  const [code, setCode] = useState(userCode ?? "");
  const [submitting, setSubmitting] = useState(false);

  const approved = status === "authorization-approved";

  setLayoutProps({
    title: approved ? "Device connected" : "Connect a device",
    description: approved ? "" : "Enter the code shown in your terminal.",
  });

  if (approved) {
    return (
      <>
        <Head title="Device connected" />
        <Alert color="green" title="You're signed in">
          Return to your terminal. You can close this window.
        </Alert>
      </>
    );
  }

  return (
    <>
      <Head title="Connect a device" />

      <form
        method="GET"
        action="/oauth/device"
        onSubmit={() => setSubmitting(true)}
      >
        <Stack gap="lg">
          {status === "authorization-denied" && (
            <Alert color="gray" title="Sign-in cancelled">
              The device was not connected.
            </Alert>
          )}

          <TextInput
            name="user_code"
            label="Code"
            description="It looks like WDJB-MJHT. Only enter a code from a terminal you're using yourself."
            value={code}
            onChange={(event) =>
              setCode(event.currentTarget.value.toUpperCase())
            }
            error={errors.user_code}
            required
            withAsterisk={false}
            autoFocus
            autoComplete="one-time-code"
            autoCapitalize="characters"
            spellCheck={false}
            styles={{ input: { fontFamily: "monospace", letterSpacing: 2 } }}
          />

          <Button type="submit" fullWidth loading={submitting}>
            Continue
          </Button>

          <Text size="xs" c="dimmed">
            Run <code>envault login</code> to get a code.
          </Text>
        </Stack>
      </form>
    </>
  );
}
