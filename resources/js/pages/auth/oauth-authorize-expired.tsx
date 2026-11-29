import { Head } from "@inertiajs/react";
import { Text } from "@mantine/core";

/**
 * Shown when an approval page was superseded by a newer authorization
 * request (a connector retry or a second tab), instead of a bare 403.
 */
export default function OauthAuthorizeExpired() {
  return (
    <>
      <Head title="Request expired" />
      <Text size="sm" c="dimmed" ta="center">
        A newer connection request replaced this one. Close this tab and start
        the connection again from Claude.
      </Text>
    </>
  );
}

OauthAuthorizeExpired.layout = {
  title: "This request has expired",
  description: "Start the connection again from Claude.",
};
