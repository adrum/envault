import { generate as generateAppKey } from "@/wayfinder/actions/App/Http/Controllers/AppKeyController";
import {
  dismiss,
  rotate,
  storeForApp,
  storeForVariable,
} from "@/wayfinder/actions/App/Http/Controllers/RotationRequestController";
import { faMagnifyingGlass } from "@fortawesome/free-solid-svg-icons";
import { FontAwesomeIcon } from "@fortawesome/react-fontawesome";
import { router } from "@inertiajs/react";
import {
  Alert,
  Button,
  Checkbox,
  Group,
  Modal,
  ScrollArea,
  Stack,
  Text,
  Textarea,
  TextInput,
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
  const [filter, setFilter] = useState("");

  useEffect(() => {
    setReason("");
    setError(null);
    setFilter("");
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

  // The filter only changes what is shown; selections outside it are kept.
  const query = filter.trim().toLowerCase();
  const allCandidates = target?.kind === "environment" ? target.variables : [];
  const shown = query
    ? allCandidates.filter((v) => v.key.toLowerCase().includes(query))
    : allCandidates;
  const shownIds = new Set(shown.map((v) => v.id));
  const hiddenSelected = selected.filter((id) => !shownIds.has(id)).length;
  const selectableShown = shown.filter((v) => !v.open_rotation_request);
  const allShownSelected =
    selectableShown.length > 0 &&
    selectableShown.every((v) => selected.includes(v.id));

  const toggleShown = () =>
    setSelected((current) =>
      allShownSelected
        ? current.filter((id) => !shownIds.has(id))
        : [
            ...current,
            ...selectableShown
              .map((v) => v.id)
              .filter((id) => !current.includes(id)),
          ],
    );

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
                {hiddenSelected > 0 && ` (${hiddenSelected} hidden by search)`}
              </Text>
            </Group>
            <Group gap="xs" mb="xs" wrap="nowrap">
              <TextInput
                placeholder="Search variables"
                value={filter}
                onChange={(e) => setFilter(e.currentTarget.value)}
                leftSection={
                  <FontAwesomeIcon
                    icon={faMagnifyingGlass}
                    className="size-3"
                  />
                }
                size="xs"
                className="flex-1"
                aria-label="Search variables"
              />
              <Button
                size="xs"
                variant="default"
                onClick={toggleShown}
                disabled={selectableShown.length === 0}
              >
                {allShownSelected
                  ? query
                    ? "Clear shown"
                    : "Clear all"
                  : query
                    ? "Select all shown"
                    : "Select all"}
              </Button>
            </Group>
            <ScrollArea.Autosize mah={280}>
              <Stack gap={6}>
                {shown.length === 0 && (
                  <Text size="sm" c="dimmed">
                    No variables match "{filter}".
                  </Text>
                )}
                {shown.map((variable) => (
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

export type RotateTarget = {
  id: number;
  reason: string;
  variableKey: string;
  appName: string;
  environmentLabel: string | null;
};

/**
 * Saves a flagged variable's new value. Saving resolves the flag; the server
 * refuses the value that was exposed.
 */
export function RotateModal({
  target,
  onClose,
}: {
  target: RotateTarget | null;
  onClose: () => void;
}) {
  const [value, setValue] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [generating, setGenerating] = useState(false);

  useEffect(() => {
    setValue("");
    setError(null);
  }, [target]);

  const generate = async () => {
    setGenerating(true);
    try {
      const response = await fetch(generateAppKey().url, {
        method: "POST",
        credentials: "same-origin",
        headers: {
          Accept: "application/json",
          "X-XSRF-TOKEN": decodeURIComponent(
            document.cookie
              .split("; ")
              .find((c) => c.startsWith("XSRF-TOKEN="))
              ?.split("=")[1] ?? "",
          ),
        },
      });
      const data = (await response.json()) as { key: string };
      setValue(data.key);
    } finally {
      setGenerating(false);
    }
  };

  const submit = () => {
    if (!target) return;
    router.post(
      rotate(target.id).url,
      { value },
      {
        preserveScroll: true,
        onStart: () => setSubmitting(true),
        onFinish: () => setSubmitting(false),
        onSuccess: onClose,
        onError: (errors: Record<string, string>) =>
          setError(errors.value ?? null),
      },
    );
  };

  return (
    <Modal
      opened={target !== null}
      onClose={onClose}
      title={`Rotate ${target?.variableKey ?? ""}`}
      size="lg"
    >
      <Stack>
        <Text size="sm" c="dimmed">
          {target?.appName}
          {target?.environmentLabel && ` · ${target.environmentLabel}`}
        </Text>
        <Alert color="orange" title="Why it needs rotating">
          {target?.reason}
        </Alert>
        <Text size="sm">
          Issue a new secret where it comes from (for example, roll the key in
          the provider's dashboard), then paste it here. Saving clears the flag.
        </Text>
        <Textarea
          label="New value"
          value={value}
          onChange={(e) => setValue(e.currentTarget.value)}
          autosize
          minRows={2}
          maxRows={12}
          error={error}
          data-autofocus
          styles={{
            input: { fontFamily: "var(--mantine-font-family-monospace)" },
          }}
        />
        <Group justify="space-between">
          <div>
            {target?.variableKey === "APP_KEY" && (
              <Button
                variant="default"
                size="xs"
                onClick={generate}
                loading={generating}
              >
                Generate APP_KEY
              </Button>
            )}
          </div>
          <Group gap="xs">
            <Button variant="default" onClick={onClose}>
              Cancel
            </Button>
            <Button onClick={submit} loading={submitting} disabled={!value}>
              Save new value
            </Button>
          </Group>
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
