import { AppColor } from "@/colors";
import {
  DismissRotationModal,
  requesterName,
  type RotationRequestSummary,
} from "@/components/rotation-modals";
import { faRotate } from "@fortawesome/free-solid-svg-icons";
import { FontAwesomeIcon } from "@fortawesome/react-fontawesome";
import { Head, Link } from "@inertiajs/react";
import { Badge, Button, Text } from "@mantine/core";
import { useState } from "react";

type RotationRow = RotationRequestSummary & {
  can_dismiss: boolean;
  variable: { id: number; key: string; app_id: number; environment_id: number };
  app: { id: number; name: string; slug: string };
  environment: { id: number; label: string; color: AppColor } | null;
};

function daysWaiting(createdAt: string): string {
  const days = Math.floor(
    (Date.now() - new Date(createdAt).getTime()) / 86_400_000,
  );
  if (days <= 0) return "today";
  return days === 1 ? "1 day" : `${days} days`;
}

export default function RotationsIndex({
  requests,
}: {
  requests: RotationRow[];
}) {
  const [dismissTarget, setDismissTarget] = useState<RotationRow | null>(null);

  return (
    <>
      <Head title="Rotations" />

      <div className="overflow-hidden rounded-md bg-background shadow">
        <div className="px-4 py-5 sm:px-6">
          <h3 className="text-lg leading-6 font-bold text-gray-900 dark:text-gray-100">
            Needs rotation
          </h3>
          <Text size="sm" c="dimmed" mt={4}>
            Secrets flagged as exposed, oldest first. A flag clears on its own
            once someone saves a new value.
          </Text>
        </div>

        {requests.length > 0 ? (
          <div className="overflow-x-auto">
            <table className="w-full">
              <thead>
                <tr className="border-y border-gray-200 dark:border-gray-700">
                  {["Variable", "App", "Reason", "Flagged", "Waiting", ""].map(
                    (heading) => (
                      <th
                        key={heading}
                        className="px-4 py-3 text-left text-xs font-semibold tracking-wider text-gray-500 uppercase sm:px-6"
                      >
                        {heading}
                      </th>
                    ),
                  )}
                </tr>
              </thead>
              <tbody>
                {requests.map((request) => (
                  <tr
                    key={request.id}
                    className="border-b border-gray-100 last:border-0 dark:border-gray-800"
                  >
                    <td className="px-4 py-3 sm:px-6">
                      <Link
                        href={`/apps/${request.app.id}?env=${request.variable.environment_id}`}
                        className="font-mono text-sm font-medium text-primary hover:underline"
                      >
                        {request.variable.key}
                      </Link>
                    </td>
                    <td className="px-4 py-3 sm:px-6">
                      <Text size="sm">{request.app.name}</Text>
                      {request.environment && (
                        <Badge
                          size="xs"
                          variant="light"
                          color={request.environment.color ?? "gray"}
                        >
                          {request.environment.label}
                        </Badge>
                      )}
                    </td>
                    <td className="max-w-sm px-4 py-3 sm:px-6">
                      <Text size="sm" lineClamp={2}>
                        {request.reason}
                      </Text>
                    </td>
                    <td className="px-4 py-3 whitespace-nowrap sm:px-6">
                      <Text size="sm">{requesterName(request)}</Text>
                      <Text size="xs" c="dimmed">
                        {new Date(request.created_at).toLocaleDateString()}
                        {request.source === "mcp" && " · via MCP"}
                      </Text>
                    </td>
                    <td className="px-4 py-3 whitespace-nowrap sm:px-6">
                      <Text size="sm">{daysWaiting(request.created_at)}</Text>
                    </td>
                    <td className="px-4 py-3 text-right sm:px-6">
                      {request.can_dismiss && (
                        <Button
                          size="compact-xs"
                          variant="subtle"
                          color="gray"
                          onClick={() => setDismissTarget(request)}
                        >
                          Dismiss
                        </Button>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        ) : (
          <div className="flex flex-col items-center gap-2 border-t border-gray-200 px-4 py-12 text-center dark:border-gray-700">
            <FontAwesomeIcon icon={faRotate} className="size-6 text-gray-400" />
            <Text fw={600}>Nothing to rotate</Text>
            <Text size="sm" c="dimmed">
              Flag a variable from its app page when a secret is exposed.
            </Text>
          </div>
        )}
      </div>

      <DismissRotationModal
        request={dismissTarget}
        variableKey={dismissTarget?.variable.key ?? ""}
        onClose={() => setDismissTarget(null)}
      />
    </>
  );
}

RotationsIndex.layout = {
  breadcrumbs: [{ title: "Rotations", href: "/rotations" }],
};
