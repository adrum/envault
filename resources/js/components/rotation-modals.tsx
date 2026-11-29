import {
  dismiss,
  storeForApp,
  storeForVariable,
} from "@/wayfinder/actions/App/Http/Controllers/RotationRequestController";
import { router } from "@inertiajs/react";
import {
  Button,
  Checkbox,
  Group,
  Modal,
  ScrollArea,
  Stack,
  Text,
  Textarea,
} from "@mantine/core";
import { useEffect, useState } from "react";

export type RotationRequestSummary = {
  id: number;
  reason: string;
  source: "web" | "api" | "mcp";
  created_at: string;
  requester: { id: number; first_name: string; last_name: string } | null;
};

export type RotationCandidate = {
  id: number;
  key: string;
  looks_secret: boolean;
  open_rotation_request: RotationRequestSummary | null;
};

type FlagTarget =
  | { kind: "variable"; variable: RotationCandidate }
  | {
      kind: "environment";
      appId: number;
      environmentId: number;
      environmentLabel: string;
      variables: RotationCandidate[];
    };

/**
 * Asks for a reason and flags one variable, or a chosen set of variables in
 * an environment, as needing rotation.
 */
export function FlagRotationModal({
  target,
  onClose,
}: {
  target: FlagTarget | null;
  onClose: () => void;
}) {
  const [reason, setReason] = useState("");
  const [selected, setSelected] = useState<number[]>([]);
  const [submitting, setSubmitting] = useState(false);
  const [error, setError] = useState<string | null>(null);

  useEffect(() => {
    setReason("");
    setError(null);
    setSelected(
      target?.kind === "environment"
        ? target.variables
            .filter((v) => v.looks_secret && !v.open_rotation_request)
            .map((v) => v.id)
        : [],
    );
  }, [target]);

  const submit = () => {
    if (!target) return;

    const options = {
      preserveScroll: true,
      onStart: () => setSubmitting(true),
      onFinish: () => setSubmitting(false),
      onSuccess: onClose,
      onError: (errors: Record<string, string>) =>
        setError(errors.reason ?? errors.variable_ids ?? null),
    };

    if (target.kind === "variable") {
      router.post(
        storeForVariable(target.variable.id).url,
        { reason },
        options,
      );
    } else {
      router.post(
        storeForApp(target.appId).url,
        {
          reason,
          environment_id: target.environmentId,
          variable_ids: selected,
        },
        options,
      );
    }
  };

  const title =
    target?.kind === "variable"
      ? `Flag ${target.variable.key} for rotation`
      : `Flag ${target?.environmentLabel ?? ""} for rotation`;

  return (
    <Modal opened={target !== null} onClose={onClose} title={title} size="lg">
      <Stack>
        <Text size="sm" c="dimmed">
          Flagged variables show a Rotate badge until someone saves a new value.
          Saving the same value again does not clear the flag.
        </Text>

        {target?.kind === "environment" && (
          <div>
            <Group justify="space-between" mb="xs">
              <Text size="sm" fw={600}>
                Variables to flag
              </Text>
              <Text size="xs" c="dimmed">
                {selected.length} selected
              </Text>
            </Group>
            <ScrollArea.Autosize mah={280}>
              <Stack gap={6}>
                {target.variables.map((variable) => (
                  <Checkbox
                    key={variable.id}
                    checked={selected.includes(variable.id)}
                    disabled={variable.open_rotation_request !== null}
                    onChange={(e) =>
                      setSelected((current) =>
                        e.currentTarget.checked
                          ? [...current, variable.id]
                          : current.filter((id) => id !== variable.id),
                      )
                    }
                    label={
                      <Text size="sm" ff="monospace">
                        {variable.key}
                        {variable.open_rotation_request && (
                          <Text span size="xs" c="dimmed" ff="text">
                            {" "}
                            (already flagged)
                          </Text>
                        )}
                      </Text>
                    }
                  />
                ))}
              </Stack>
            </ScrollArea.Autosize>
          </div>
        )}

        <Textarea
          label="Reason"
          description="Where was it exposed? This shows up on the flag, in the audit log and in notifications."
          placeholder="Found in the git history of the marketing-site repo"
          value={reason}
          onChange={(e) => setReason(e.currentTarget.value)}
          autosize
          minRows={2}
          error={error}
          data-autofocus
        />

        <Group justify="flex-end">
          <Button variant="default" onClick={onClose}>
            Cancel
          </Button>
          <Button
            color="orange"
            onClick={submit}
            loading={submitting}
            disabled={
              !reason.trim() ||
              (target?.kind === "environment" && selected.length === 0)
            }
          >
            Flag for rotation
          </Button>
        </Group>
      </Stack>
    </Modal>
  );
}

/**
 * Closes a rotation flag as a false positive, with an optional note.
 */
export function DismissRotationModal({
  request,
  variableKey,
  onClose,
}: {
  request: RotationRequestSummary | null;
  variableKey: string;
  onClose: () => void;
}) {
  const [note, setNote] = useState("");
  const [submitting, setSubmitting] = useState(false);

  useEffect(() => setNote(""), [request]);

  const submit = () => {
    if (!request) return;
    router.post(
      dismiss(request.id).url,
      { note },
      {
        preserveScroll: true,
        onStart: () => setSubmitting(true),
        onFinish: () => setSubmitting(false),
        onSuccess: onClose,
      },
    );
  };

  return (
    <Modal
      opened={request !== null}
      onClose={onClose}
      title={`Dismiss rotation flag on ${variableKey}`}
    >
      <Stack>
        <Text size="sm" c="dimmed">
          Only dismiss a flag when the value was never really exposed, such as a
          test key or a false match. To clear a real leak, save a new value
          instead.
        </Text>
        <Textarea
          label="Note"
          placeholder="It was the Stripe test key, not the live one"
          value={note}
          onChange={(e) => setNote(e.currentTarget.value)}
          autosize
          minRows={2}
        />
        <Group justify="flex-end">
          <Button variant="default" onClick={onClose}>
            Cancel
          </Button>
          <Button color="red" onClick={submit} loading={submitting}>
            Dismiss flag
          </Button>
        </Group>
      </Stack>
    </Modal>
  );
}

export function requesterName(request: RotationRequestSummary): string {
  return request.requester
    ? `${request.requester.first_name} ${request.requester.last_name}`.trim()
    : "someone";
}
