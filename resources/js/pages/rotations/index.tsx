import { AppColor } from "@/colors";
import type { GeneratorDescriptor } from "@/components/value-generator";
import {
  DismissRotationModal,
  RotateModal,
  requesterName,
  type RotateTarget,
  type RotationRequestSummary,
} from "@/components/rotation-modals";
import { faEllipsis, faRotate } from "@fortawesome/free-solid-svg-icons";
import { FontAwesomeIcon } from "@fortawesome/react-fontawesome";
import { Head, Link } from "@inertiajs/react";
import { ActionIcon, Badge, Button, Group, Menu, Text } from "@mantine/core";
import { useState } from "react";

type RotationRow = RotationRequestSummary & {
  can_dismiss: boolean;
  can_rotate: boolean;
  generator: GeneratorDescriptor | null;
  variable: { id: number; key: string; app_id: number; environment_id: number };
  app: { id: number; name: string; slug: string };
  environment: { id: number; label: string; color: AppColor } | null;
};

function daysWaiting(createdAt: string): string {
  const days = Math.floor(
    (Date.now() - new Date(createdAt).getTime()) / 86_400_000,
  );
  if (days <= 0) return "today";
  return days === 1 ? "1 day ago" : `${days} days ago`;
}

export default function RotationsIndex({
  requests,
}: {
  requests: RotationRow[];
}) {
  const [dismissTarget, setDismissTarget] = useState<RotationRow | null>(null);
  const [rotateTarget, setRotateTarget] = useState<RotateTarget | null>(null);

  const appUrl = (request: RotationRow) =>
    `/apps/${request.app.id}?env=${request.variable.environment_id}`;
  const variableUrl = (request: RotationRow) =>
    `${appUrl(request)}&variable=${request.variable.id}`;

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
                  {["Variable", "App", "Reason", "Flagged", ""].map(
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
                        href={variableUrl(request)}
                        className="font-mono text-sm font-medium text-primary hover:underline"
                      >
                        {request.variable.key}
                      </Link>
                    </td>
                    <td className="px-4 py-3 whitespace-nowrap sm:px-6">
                      <Link
                        href={`/apps/${request.app.id}`}
                        className="block text-sm text-gray-900 hover:underline dark:text-gray-100"
                      >
                        {request.app.name}
                      </Link>
                      {request.environment && (
                        <Badge
                          size="xs"
                          variant="light"
                          color={request.environment.color ?? "gray"}
                          component={Link}
                          href={appUrl(request)}
                          className="cursor-pointer"
                        >
                          {request.environment.label}
                        </Badge>
                      )}
                    </td>
                    <td className="min-w-56 px-4 py-3 sm:px-6">
                      <Text size="sm" lineClamp={2}>
                        {request.reason}
                      </Text>
                    </td>
                    <td className="px-4 py-3 whitespace-nowrap sm:px-6">
                      <Text size="sm">{requesterName(request)}</Text>
                      <Text
                        size="xs"
                        c="dimmed"
                        title={new Date(request.created_at).toLocaleString()}
                      >
                        {daysWaiting(request.created_at)}
                        {request.source === "mcp" && " · via MCP"}
                      </Text>
                    </td>
                    <td className="px-4 py-3 sm:px-6">
                      <Group gap={4} justify="flex-end" wrap="nowrap">
                        {request.can_rotate ? (
                          <Button
                            size="xs"
                            leftSection={<FontAwesomeIcon icon={faRotate} />}
                            onClick={() =>
                              setRotateTarget({
                                id: request.id,
                                reason: request.reason,
                                variableId: request.variable.id,
                                variableKey: request.variable.key,
                                generator: request.generator,
                                appName: request.app.name,
                                environmentLabel:
                                  request.environment?.label ?? null,
                              })
                            }
                          >
                            Rotate
                          </Button>
                        ) : (
                          <Button
                            size="xs"
                            variant="default"
                            component={Link}
                            href={appUrl(request)}
                          >
                            Open app
                          </Button>
                        )}
                        {request.can_dismiss && (
                          <Menu position="bottom-end" withinPortal>
                            <Menu.Target>
                              <ActionIcon
                                variant="subtle"
                                color="gray"
                                aria-label={`More actions for ${request.variable.key}`}
                              >
                                <FontAwesomeIcon icon={faEllipsis} />
                              </ActionIcon>
                            </Menu.Target>
                            <Menu.Dropdown>
                              <Menu.Item
                                onClick={() => setDismissTarget(request)}
                              >
                                Dismiss as false positive
                              </Menu.Item>
                            </Menu.Dropdown>
                          </Menu>
                        )}
                      </Group>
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

      <RotateModal
        target={rotateTarget}
        onClose={() => setRotateTarget(null)}
      />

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
