import { AppColor } from "@/colors";
import {
  DismissRotationModal,
  FlagRotationModal,
  requesterName,
  type RotationCandidate,
  type RotationRequestSummary,
} from "@/components/rotation-modals";
import {
  ValueGenerator,
  type GeneratorDescriptor,
} from "@/components/value-generator";
import { WarningsModal, type Warning } from "@/components/warnings-modal";
import {
  duplicateActiveKeys,
  envToNestedJson,
  keysLookNested,
  nestedJsonToEnv,
  parseEnvFile,
  serializeEnvFile,
} from "@/lib/env-json";
import { generate as generateAppKey } from "@/wayfinder/actions/App/Http/Controllers/AppKeyController";
import { preflight as preflightWarnings } from "@/wayfinder/actions/App/Http/Controllers/EnvironmentWarningController";
import { javascript } from "@codemirror/lang-javascript";
import { StreamLanguage } from "@codemirror/language";
import { oneDark } from "@codemirror/theme-one-dark";
import {
  faCheck,
  faChevronLeft,
  faChevronRight,
  faClipboard,
  faPencil,
  faRotate,
  faRotateLeft,
  faTrash,
  faUpload,
} from "@fortawesome/free-solid-svg-icons";
import { FontAwesomeIcon } from "@fortawesome/react-fontawesome";
import { Head, Link, router, setLayoutProps, usePage } from "@inertiajs/react";
import {
  ActionIcon,
  Alert,
  Badge,
  Button,
  Code,
  CopyButton,
  Group,
  Modal,
  Select,
  Stack,
  Switch,
  Text,
  Textarea,
  TextInput,
  Tooltip,
} from "@mantine/core";
import { useDisclosure, useWindowEvent } from "@mantine/hooks";
import { notifications } from "@mantine/notifications";
import CodeMirror from "@uiw/react-codemirror";
import { useEffect, useRef, useState } from "react";

// Simple .env syntax highlighting. A boolean flag tracks whether we are inside
// a multiline quoted value so PEM keys and similar payloads stay coloured.
type EnvLangState = { inString: false } | { inString: true; quote: '"' | "'" };
const envLanguage = StreamLanguage.define<EnvLangState>({
  // Lets the editor's toggle-comment shortcut (Cmd/Ctrl+/) work on env lines.
  languageData: { commentTokens: { line: "#" } },
  startState: () => ({ inString: false }),
  token(stream, state) {
    if (state.inString) {
      const quote = state.quote;
      while (!stream.eol()) {
        if (quote === '"' && stream.peek() === "\\") {
          stream.next();
          if (!stream.eol()) stream.next();
          continue;
        }
        if (stream.peek() === quote) {
          stream.next();
          (state as EnvLangState as { inString: boolean }).inString = false;
          return "string";
        }
        stream.next();
      }
      return "string";
    }
    if (stream.sol() && stream.match(/^#.*/)) {
      return "comment";
    }
    if (stream.sol() && stream.match(/^[A-Za-z_][A-Za-z0-9_]*/)) {
      if (stream.peek() === "=") {
        return "variableName";
      }
      stream.skipToEnd();
      return null;
    }
    if (stream.eat("=")) {
      return "operator";
    }
    const ch = stream.peek();
    if (ch === '"' || ch === "'") {
      stream.next();
      (
        state as EnvLangState as { inString: boolean; quote: '"' | "'" }
      ).inString = true;
      (state as EnvLangState as { inString: boolean; quote: '"' | "'" }).quote =
        ch;
      return "string";
    }
    stream.next();
    return null;
  },
});

type VariableVersion = {
  id: number;
  value: string;
  created_at: string;
  user: { id: number; first_name: string; last_name: string } | null;
};

type Variable = {
  id: number;
  key: string;
  is_commented: boolean;
  comment_prefix: string | null;
  latest_version: VariableVersion | null;
  versions: VariableVersion[];
  looks_secret: boolean;
  generator: GeneratorDescriptor | null;
  open_rotation_request: RotationRequestSummary | null;
};

type EnvironmentType = {
  id: number;
  name: string;
  color: string;
  per_app_limit: number | null;
};

type Environment = {
  id: number;
  label: string;
  slug: string;
  color: AppColor | undefined;
  variables: Variable[];
  environment_type: EnvironmentType | null;
};

type AppData = {
  id: number;
  name: string;
  slug: string;
  environments: Environment[];
};

type ModalMode = "view" | "edit" | null;

function CopyIconButton({ value, label }: { value: string; label: string }) {
  return (
    <CopyButton value={value}>
      {({ copied, copy }) => (
        <Tooltip label={copied ? "Copied" : label} withArrow>
          <ActionIcon
            variant="default"
            size="lg"
            onClick={copy}
            color={copied ? "teal" : undefined}
            aria-label={label}
          >
            <FontAwesomeIcon
              icon={copied ? faCheck : faClipboard}
              className="size-4"
            />
          </ActionIcon>
        </Tooltip>
      )}
    </CopyButton>
  );
}

export default function AppShow({
  app,
  setupTokens,
  canManage,
  canCreateVariable,
  canDismissRotation,
}: {
  app: AppData;
  setupTokens: Record<number, string>;
  canManage: boolean;
  canCreateVariable: boolean;
  canDismissRotation: boolean;
}) {
  const initialEnvId = (() => {
    if (typeof window !== "undefined") {
      const params = new URLSearchParams(window.location.search);
      const envParam = params.get("env");
      if (envParam && app.environments.some((e) => String(e.id) === envParam)) {
        return envParam;
      }
    }
    return String(app.environments[0]?.id || "");
  })();

  const [activeEnv, setActiveEnvState] = useState<string>(initialEnvId);
  const currentEnv = app.environments.find((e) => String(e.id) === activeEnv);

  const setActiveEnv = (envId: string) => {
    setActiveEnvState(envId);
    const url = new URL(window.location.href);
    url.searchParams.set("env", envId);
    window.history.replaceState({}, "", url.toString());
  };
  const [importOpened, { open: openImport, close: closeImport }] =
    useDisclosure(false);

  // Variable modal state
  const [selectedVariable, setSelectedVariable] = useState<Variable | null>(
    null,
  );
  const [modalMode, setModalMode] = useState<ModalMode>(null);
  const [editKey, setEditKey] = useState("");
  const [editValue, setEditValue] = useState("");
  const [editCommented, setEditCommented] = useState(false);

  // Rollback modal
  const [rollbackVariable, setRollbackVariable] = useState<Variable | null>(
    null,
  );

  // Delete confirmation
  const [deleteVariable, setDeleteVariable] = useState<Variable | null>(null);

  // Rotation flags
  const [flagTarget, setFlagTarget] =
    useState<React.ComponentProps<typeof FlagRotationModal>["target"]>(null);
  const [dismissTarget, setDismissTarget] = useState<Variable | null>(null);
  const rotationCandidates: RotationCandidate[] = (currentEnv?.variables ?? [])
    .filter((v) => v.key !== "")
    .map((v) => ({
      id: v.id,
      key: v.key,
      looks_secret: v.looks_secret,
      open_rotation_request: v.open_rotation_request,
    }));
  const openFlagCount = rotationCandidates.filter(
    (v) => v.open_rotation_request,
  ).length;

  // Keep the open variable modal in sync after a flag or dismissal reloads props.
  useEffect(() => {
    setSelectedVariable((current) => {
      if (!current) return current;
      const fresh = app.environments
        .flatMap((env) => env.variables)
        .find((v) => v.id === current.id);
      return fresh ?? current;
    });
  }, [app]);

  // Create form
  const [newKey, setNewKey] = useState("");
  const [newValue, setNewValue] = useState("");
  const [saving, setSaving] = useState(false);
  const [importContent, setImportContent] = useState("");
  const fileInputRef = useRef<HTMLInputElement>(null);
  const [bulkOpened, { open: openBulk, close: closeBulk }] =
    useDisclosure(false);
  const [bulkContent, setBulkContent] = useState("");
  const [bulkJsonMode, setBulkJsonMode] = useState(false);
  const [bulkJsonContent, setBulkJsonContent] = useState("");
  const [bulkJsonError, setBulkJsonError] = useState<string | null>(null);
  const [bulkSaveError, setBulkSaveError] = useState<string | null>(null);
  const [bulkConfirmOpen, setBulkConfirmOpen] = useState(false);
  const [pendingWarnings, setPendingWarnings] = useState<Warning[]>([]);
  const [pendingAction, setPendingAction] = useState<(() => void) | null>(null);
  const [warningsLoading, setWarningsLoading] = useState(false);
  let bulkJsonValid = true;
  let bulkJsonParseError: string | null = null;
  if (bulkJsonMode && bulkJsonContent.trim()) {
    try {
      nestedJsonToEnv(bulkJsonContent);
    } catch (err) {
      bulkJsonValid = false;
      bulkJsonParseError = err instanceof Error ? err.message : "Invalid JSON";
    }
  }
  const jsonModeEnabled = usePage().props.features.jsonMode;
  const pageErrors = usePage().props.errors;

  const [altPressed, setAltPressed] = useState(false);
  useWindowEvent("keydown", (e) => setAltPressed(e.altKey));
  useWindowEvent("keyup", (e) => setAltPressed(e.altKey));
  useWindowEvent("blur", () => setAltPressed(false));

  const envText = serializeEnvFile(
    (currentEnv?.variables ?? []).map((v) => ({
      key: v.key,
      value: v.latest_version?.value ?? "",
      commented: v.is_commented,
      prefix: v.comment_prefix,
    })),
  );
  const looksNested =
    jsonModeEnabled &&
    keysLookNested(
      (currentEnv?.variables ?? [])
        .filter((v) => !v.is_commented)
        .map((v) => v.key),
    );

  // A key may only be set once by uncommented lines; commented-out lines can
  // repeat it. The bulk editor refuses to save content that breaks that rule.
  const duplicateKeysMessage = (content: string): string | null => {
    const keys = duplicateActiveKeys(parseEnvFile(content));
    if (keys.length === 0) return null;
    return `${keys.join(", ")} ${keys.length === 1 ? "is" : "are"} set more than once. Comment out or remove the extra lines.`;
  };
  const editKeyConflict =
    !!selectedVariable &&
    !editCommented &&
    (editKey !== selectedVariable.key || selectedVariable.is_commented) &&
    (currentEnv?.variables ?? []).some(
      (v) =>
        v.id !== selectedVariable.id && !v.is_commented && v.key === editKey,
    );
  // Default to JSON when the variables look nested; Option inverts the default.
  const copyAsJson =
    jsonModeEnabled && (looksNested ? !altPressed : altPressed);
  let copyValue = envText;
  if (copyAsJson) {
    try {
      copyValue = envToNestedJson(envText);
    } catch {
      copyValue = envText;
    }
  }

  useEffect(() => {
    setLayoutProps({
      breadcrumbs: [
        { title: "Apps", href: "/apps" },
        { title: app.name, href: `/apps/${app.id}` },
      ],
      headerAction: canManage ? (
        <Button
          component={Link}
          href={`/apps/${app.id}/edit`}
          leftSection={<FontAwesomeIcon icon={faPencil} />}
        >
          Manage App
        </Button>
      ) : undefined,
    });
  }, [app, canManage]);

  const currentSetupToken = currentEnv ? setupTokens[currentEnv.id] : null;
  // One login per computer, then link each project: no token on the command line.
  const linkCommand = currentEnv
    ? `envault login ${window.location.host}\nenvault link --app ${app.slug} --env ${currentEnv.slug}`
    : "";
  const setupCommand =
    currentEnv && currentSetupToken
      ? `npx envault ${window.location.host} ${app.id} ${currentSetupToken}`
      : null;

  // Open view modal
  const openViewModal = (variable: Variable) => {
    setSelectedVariable(variable);
    setEditKey(variable.key);
    setEditValue(variable.latest_version?.value ?? "");
    setEditCommented(variable.is_commented);
    setModalMode("view");
  };

  // Open a variable linked with ?variable={id} (e.g. from the rotations page) once on load.
  useEffect(() => {
    const variableId = new URLSearchParams(window.location.search).get(
      "variable",
    );
    const linked = app.environments
      .flatMap((env) => env.variables)
      .find((v) => String(v.id) === variableId);
    if (linked) {
      openViewModal(linked);
      const url = new URL(window.location.href);
      url.searchParams.delete("variable");
      window.history.replaceState({}, "", url.toString());
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Switch to edit mode
  const switchToEdit = () => {
    setModalMode("edit");
  };

  // Switch back to view mode
  const switchToView = () => {
    if (selectedVariable) {
      setEditKey(selectedVariable.key);
      setEditValue(selectedVariable.latest_version?.value ?? "");
      setEditCommented(selectedVariable.is_commented);
    }
    setModalMode("view");
  };

  // Close variable modal
  const closeVariableModal = () => {
    setSelectedVariable(null);
    setModalMode(null);
  };

  const currentEnvValueMap = (): Record<string, string> => {
    const map: Record<string, string> = {};
    for (const v of currentEnv?.variables ?? []) {
      if (v.is_commented) continue;
      map[v.key] = v.latest_version?.value ?? "";
    }
    return map;
  };

  const parseEnvToMap = (env: string): Record<string, string> => {
    const map: Record<string, string> = {};
    for (const { key, value, commented } of parseEnvFile(env)) {
      if (commented) continue;
      map[key] = value;
    }
    return map;
  };

  const runWithWarnings = async (
    values: Record<string, string>,
    action: () => void,
  ) => {
    if (!currentEnv) {
      action();
      return;
    }
    setWarningsLoading(true);
    try {
      const res = await fetch(
        preflightWarnings({ app: app.id, environment: currentEnv.id }).url,
        {
          method: "POST",
          credentials: "same-origin",
          headers: {
            "Content-Type": "application/json",
            Accept: "application/json",
            "X-XSRF-TOKEN": decodeURIComponent(
              document.cookie
                .split("; ")
                .find((c) => c.startsWith("XSRF-TOKEN="))
                ?.split("=")[1] ?? "",
            ),
          },
          body: JSON.stringify({ values }),
        },
      );
      if (!res.ok) {
        action();
        return;
      }
      const data: { warnings: Warning[] } = await res.json();
      if (data.warnings.length === 0) {
        action();
        return;
      }
      setPendingWarnings(data.warnings);
      setPendingAction(() => action);
    } catch {
      action();
    } finally {
      setWarningsLoading(false);
    }
  };

  const closeWarningsModal = () => {
    setPendingWarnings([]);
    setPendingAction(null);
  };

  const confirmWarnings = () => {
    const action = pendingAction;
    closeWarningsModal();
    action?.();
  };

  const handleGenerateAppKey = async () => {
    try {
      const res = await fetch(generateAppKey().url, {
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
      if (!res.ok) return;
      const data: { key: string } = await res.json();

      if (newKey === "APP_KEY") {
        setNewValue(data.key);
        closeWarningsModal();
        return;
      }

      await navigator.clipboard.writeText(data.key);
      notifications.show({
        title: "APP_KEY copied",
        message:
          "A fresh APP_KEY was copied to your clipboard. Paste it as the value.",
        color: "green",
      });
    } catch {
      // Network or clipboard error — silently no-op; user can retry.
    }
  };

  const handleCreateVariable = (e: React.FormEvent) => {
    e.preventDefault();
    if (!newKey.trim()) return;

    const submit = () => {
      setSaving(true);
      router.post(
        `/apps/${app.id}/variables`,
        { key: newKey, value: newValue, environment_id: currentEnv?.id },
        {
          onSuccess: () => {
            setNewKey("");
            setNewValue("");
            setSaving(false);
          },
          onError: () => setSaving(false),
          preserveScroll: true,
        },
      );
    };

    const proposed = { ...currentEnvValueMap(), [newKey]: newValue };
    void runWithWarnings(proposed, submit);
  };

  const handleImport = () => {
    setSaving(true);
    router.post(
      `/apps/${app.id}/variables/import`,
      { env_content: importContent, environment_id: currentEnv?.id },
      {
        onSuccess: () => {
          closeImport();
          setImportContent("");
          setSaving(false);
        },
        onError: () => setSaving(false),
        preserveScroll: true,
      },
    );
  };

  const handleEditVariable = () => {
    if (!selectedVariable) return;
    setSaving(true);
    const data: Record<string, string | boolean> = {};
    if (editKey !== selectedVariable.key) data.key = editKey;
    if (editValue !== (selectedVariable.latest_version?.value ?? ""))
      data.value = editValue;
    if (editCommented !== selectedVariable.is_commented)
      data.is_commented = editCommented;

    router.patch(`/variables/${selectedVariable.id}`, data, {
      onSuccess: () => {
        closeVariableModal();
        setSaving(false);
      },
      onError: () => setSaving(false),
      preserveScroll: true,
    });
  };

  const handleDeleteVariable = () => {
    if (!deleteVariable) return;
    setSaving(true);
    router.delete(`/variables/${deleteVariable.id}`, {
      onSuccess: () => {
        setDeleteVariable(null);
        closeVariableModal();
        setSaving(false);
      },
      onError: () => setSaving(false),
      preserveScroll: true,
    });
  };

  const handleRollback = (versionId: number) => {
    if (!rollbackVariable) return;
    setSaving(true);
    router.post(
      `/variables/${rollbackVariable.id}/rollback`,
      { version_id: versionId },
      {
        onSuccess: () => {
          setRollbackVariable(null);
          closeVariableModal();
          setSaving(false);
        },
        onError: () => setSaving(false),
        preserveScroll: true,
      },
    );
  };

  const openBulkEdit = () => {
    const envVariables = currentEnv?.variables ?? [];

    // Group by prefix (everything before the first underscore of the key)
    let lastPrefix = "";
    const grouped: string[] = [];
    for (const v of envVariables) {
      const underscoreIndex = v.key.indexOf("_");
      const prefix =
        underscoreIndex > 0 ? v.key.substring(0, underscoreIndex) : v.key;
      if (lastPrefix && prefix !== lastPrefix) {
        grouped.push("");
      }
      lastPrefix = prefix;
      grouped.push(
        serializeEnvFile([
          {
            key: v.key,
            value: v.latest_version?.value ?? "",
            commented: v.is_commented,
            prefix: v.comment_prefix,
          },
        ]),
      );
    }

    const flat = grouped.join("\n");
    setBulkContent(flat);
    if (looksNested) {
      try {
        setBulkJsonContent(envToNestedJson(flat, { comments: true }));
        setBulkJsonMode(true);
      } catch {
        setBulkJsonContent("");
        setBulkJsonMode(false);
      }
    } else {
      setBulkJsonContent("");
      setBulkJsonMode(false);
    }
    setBulkJsonError(null);
    setBulkSaveError(null);
    openBulk();
  };

  const toggleBulkJsonMode = (enabled: boolean) => {
    if (enabled) {
      try {
        setBulkJsonContent(envToNestedJson(bulkContent, { comments: true }));
        setBulkJsonError(null);
        setBulkJsonMode(true);
      } catch (err) {
        setBulkJsonError(
          err instanceof Error ? err.message : "Failed to parse env content",
        );
      }
      return;
    }
    try {
      setBulkContent(nestedJsonToEnv(bulkJsonContent));
      setBulkJsonError(null);
      setBulkJsonMode(false);
    } catch (err) {
      setBulkJsonError(err instanceof Error ? err.message : "Invalid JSON");
    }
  };

  const isProductionEnv =
    currentEnv?.environment_type?.name?.toLowerCase() === "production";

  const resolveBulkEnvContent = (): string | null => {
    if (!bulkJsonMode) return bulkContent;
    try {
      const env = nestedJsonToEnv(bulkJsonContent);
      setBulkJsonError(null);
      return env;
    } catch (err) {
      setBulkJsonError(err instanceof Error ? err.message : "Invalid JSON");
      return null;
    }
  };

  const handleBulkSaveAttempt = () => {
    const env = resolveBulkEnvContent();
    if (env === null) return;
    const duplicateError = duplicateKeysMessage(env);
    setBulkSaveError(duplicateError);
    if (duplicateError) return;
    const proceed = () => {
      if (isProductionEnv) {
        setBulkConfirmOpen(true);
        return;
      }
      executeBulkSave(env);
    };
    void runWithWarnings(parseEnvToMap(env), proceed);
  };

  const executeBulkSave = (envOverride?: string) => {
    const env = envOverride ?? resolveBulkEnvContent();
    if (env === null) return;
    setSaving(true);
    setBulkConfirmOpen(false);
    router.post(
      `/apps/${app.id}/variables/import`,
      { env_content: env, environment_id: currentEnv?.id },
      {
        onSuccess: () => {
          closeBulk();
          setSaving(false);
        },
        onError: () => setSaving(false),
        preserveScroll: true,
      },
    );
  };

  const handleFileUpload = (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (!file) return;
    const reader = new FileReader();
    reader.onload = (event) => {
      setImportContent(event.target?.result as string);
    };
    reader.readAsText(file);
    e.target.value = "";
  };

  return (
    <>
      <Head title={app.name} />

      {/* API path (app slug / environment slug) */}
      {(() => {
        const envSlug = (currentEnv?.slug ?? "").toLowerCase();
        const apiPath = envSlug ? `${app.slug}/${envSlug}` : app.slug;
        return (
          <Group gap="xs" mb="md">
            <Text size="sm" c="white">
              API path:
            </Text>
            <Code>{apiPath}</Code>
            <CopyButton value={apiPath}>
              {({ copied, copy }) => (
                <ActionIcon
                  variant="subtle"
                  color={copied ? "green" : "white"}
                  size="sm"
                  onClick={copy}
                  aria-label="Copy API path"
                >
                  <FontAwesomeIcon
                    icon={copied ? faCheck : faClipboard}
                    className="size-3"
                  />
                </ActionIcon>
              )}
            </CopyButton>
          </Group>
        );
      })()}

      {/* Set up this app */}
      {currentEnv && (
        <div className="mb-6 overflow-hidden rounded-md border border-border bg-background shadow">
          <div className="flex flex-wrap items-baseline justify-between gap-2 px-4 py-5 sm:px-6">
            <h3 className="text-lg leading-6 font-bold text-gray-900 dark:text-gray-100">
              Set up this app
            </h3>
            <a
              href="https://adrum.github.io/envault-cli/"
              target="_blank"
              rel="noreferrer"
              className="text-sm text-primary hover:underline"
            >
              Install the Envault CLI
            </a>
          </div>
          <div className="flex items-stretch border-t border-gray-200 dark:border-gray-700">
            <div className="flex min-w-0 flex-1 items-center overflow-x-auto bg-gray-800 px-4 py-4 sm:px-6">
              <code className="font-mono text-sm whitespace-pre text-gray-200">
                {linkCommand}
              </code>
            </div>
            <CopyButton value={linkCommand}>
              {({ copied, copy }) => (
                <button
                  onClick={copy}
                  className="flex items-center gap-2 border-l border-gray-700 bg-white px-6 py-4 text-sm font-medium text-gray-700 transition-colors hover:bg-gray-50 dark:bg-gray-900 dark:text-gray-200 dark:hover:bg-gray-800"
                >
                  <FontAwesomeIcon
                    icon={copied ? faCheck : faClipboard}
                    className="size-4"
                  />
                  {copied ? "Copied" : "Copy"}
                </button>
              )}
            </CopyButton>
          </div>
          {setupCommand && (
            <details className="border-t border-gray-200 px-4 py-3 text-sm sm:px-6 dark:border-gray-700">
              <summary className="cursor-pointer text-gray-500">
                Using <code>npx envault</code>?
              </summary>
              <p className="mt-2 text-gray-500">
                The Node.js CLI connects with a one-time setup token (valid for
                10 minutes):
              </p>
              <code className="mt-1 block font-mono break-all">
                {setupCommand}
              </code>
            </details>
          )}
        </div>
      )}

      {/* Environment Tabs & Variables */}
      <div className="mb-6 overflow-hidden rounded-md bg-background shadow">
        <div className="flex flex-wrap items-center justify-between gap-3 px-4 py-5 sm:px-6">
          <div className="flex items-center gap-3">
            <h3 className="text-lg leading-6 font-bold text-gray-900 dark:text-gray-100">
              Variables
            </h3>
            {app.environments.length > 1 && (
              <Select
                data={app.environments.map((env) => ({
                  value: String(env.id),
                  label: env.label,
                }))}
                value={activeEnv}
                onChange={(v) => v && setActiveEnv(v)}
                size="xs"
                w={160}
                leftSection={
                  <span
                    className="size-2.5 rounded-full"
                    style={{
                      backgroundColor: `var(--mantine-color-${currentEnv?.color ?? "gray"}-5)`,
                    }}
                  />
                }
                styles={{
                  input: {
                    borderColor: `var(--mantine-color-${currentEnv?.color ?? "gray"}-5)`,
                    fontWeight: 600,
                  },
                }}
              />
            )}
            {app.environments.length === 1 && (
              <Badge
                size="sm"
                variant="light"
                color={currentEnv?.color ?? "gray"}
              >
                {currentEnv?.label}
              </Badge>
            )}
          </div>
          <Group gap="xs">
            {openFlagCount > 0 && (
              <Badge
                variant="filled"
                color="orange"
                leftSection={<FontAwesomeIcon icon={faRotate} />}
              >
                {openFlagCount} to rotate
              </Badge>
            )}
            {rotationCandidates.length > 0 && currentEnv && (
              <Button
                variant="subtle"
                size="xs"
                color="orange"
                leftSection={<FontAwesomeIcon icon={faRotate} />}
                onClick={() =>
                  setFlagTarget({
                    kind: "environment",
                    appId: app.id,
                    environmentId: currentEnv.id,
                    environmentLabel: currentEnv.label,
                    variables: rotationCandidates,
                  })
                }
              >
                Flag for rotation
              </Button>
            )}
            <Button
              variant="subtle"
              size="xs"
              leftSection={<FontAwesomeIcon icon={faPencil} />}
              onClick={openBulkEdit}
            >
              Bulk Edit
            </Button>
            {(currentEnv?.variables.length ?? 0) > 0 && (
              <CopyButton value={copyValue}>
                {({ copied, copy }) => (
                  <Button
                    variant="subtle"
                    size="xs"
                    leftSection={
                      <FontAwesomeIcon icon={copied ? faCheck : faClipboard} />
                    }
                    onClick={copy}
                    color={copied ? "teal" : undefined}
                    title={
                      jsonModeEnabled
                        ? looksNested
                          ? "Hold Option to copy as .env"
                          : "Hold Option to copy as .env.json"
                        : undefined
                    }
                  >
                    {copied
                      ? "Copied!"
                      : copyAsJson
                        ? "Copy .env.json"
                        : "Copy .env"}
                  </Button>
                )}
              </CopyButton>
            )}
          </Group>
        </div>

        {(currentEnv?.variables.length ?? 0) > 0 ? (
          <ul>
            {(currentEnv?.variables ?? []).map((variable) => (
              <li
                key={variable.id}
                className="border-t border-gray-200 dark:border-gray-700"
              >
                <button
                  type="button"
                  onClick={() => openViewModal(variable)}
                  className="flex w-full items-center justify-between px-4 py-4 text-left transition-colors duration-150 hover:bg-gray-50 focus:bg-gray-100 focus:outline-none sm:px-6 dark:hover:bg-gray-800 dark:focus:bg-gray-800"
                >
                  <div className="min-w-0 flex-1">
                    {variable.key === "" ? (
                      <Text
                        size="sm"
                        c="dimmed"
                        ff="monospace"
                        truncate
                        className="whitespace-pre"
                      >
                        {(variable.comment_prefix ?? "# ") +
                          (variable.latest_version?.value ?? "")}
                      </Text>
                    ) : variable.is_commented ? (
                      <Group gap="xs">
                        <Text
                          size="sm"
                          fw={500}
                          c="dimmed"
                          ff="monospace"
                          className="whitespace-pre"
                        >
                          {(variable.comment_prefix ?? "# ") + variable.key}
                        </Text>
                        <Badge size="xs" variant="light" color="gray">
                          Commented out
                        </Badge>
                      </Group>
                    ) : (
                      <Group gap="xs">
                        <Text size="sm" fw={500} className="text-primary!">
                          {variable.key}
                        </Text>
                        {variable.open_rotation_request && (
                          <Tooltip
                            label={`Flagged by ${requesterName(variable.open_rotation_request)} on ${new Date(variable.open_rotation_request.created_at).toLocaleDateString()}: ${variable.open_rotation_request.reason}`}
                            multiline
                            maw={320}
                          >
                            <Badge size="xs" variant="filled" color="orange">
                              Rotate
                            </Badge>
                          </Tooltip>
                        )}
                      </Group>
                    )}
                    <Text size="xs" c="dimmed" mt={2}>
                      {variable.latest_version
                        ? `Updated ${new Date(variable.latest_version.created_at).toLocaleDateString()}`
                        : "No value set"}
                    </Text>
                  </div>
                  <FontAwesomeIcon
                    icon={faChevronRight}
                    className="size-4 text-gray-400"
                  />
                </button>
              </li>
            ))}
          </ul>
        ) : (
          <div className="border-t border-gray-200 px-4 py-4 sm:px-6 dark:border-gray-700">
            <Text size="sm" c="dimmed">
              No variables here yet!
            </Text>
          </div>
        )}
      </div>

      {/* New variable (inline form) */}
      {canCreateVariable && (
        <div className="overflow-hidden rounded-md bg-background shadow">
          <div className="px-4 py-5 sm:px-6">
            <h3 className="text-lg leading-6 font-bold text-gray-900 dark:text-gray-100">
              New variable
            </h3>
          </div>
          <form onSubmit={handleCreateVariable}>
            <div className="border-t border-gray-200 px-4 py-5 sm:px-6 dark:border-gray-700">
              <div className="flex items-center gap-4 border-b border-gray-100 pb-5 dark:border-gray-800">
                <label className="w-16 shrink-0 text-sm font-medium text-gray-700 dark:text-gray-300">
                  Key
                </label>
                <TextInput
                  placeholder="MAIL_USERNAME"
                  value={newKey}
                  onChange={(e) =>
                    setNewKey(e.currentTarget.value.toUpperCase())
                  }
                  className="flex-1"
                  error={pageErrors?.key}
                />
              </div>
              <div className="flex items-center gap-4 pt-5">
                <label className="w-16 shrink-0 text-sm font-medium text-gray-700 dark:text-gray-300">
                  Value
                </label>
                <TextInput
                  placeholder="3c683983b21e1f"
                  value={newValue}
                  onChange={(e) => setNewValue(e.currentTarget.value)}
                  className="flex-1"
                  error={pageErrors?.value}
                />
              </div>
            </div>
            <div className="flex items-center justify-between border-t border-gray-200 px-4 py-4 sm:px-6 dark:border-gray-700">
              <Button variant="outline" onClick={openImport} type="button">
                Import
              </Button>
              <Button
                type="submit"
                loading={saving}
                disabled={!newKey.trim()}
                leftSection={<FontAwesomeIcon icon={faCheck} />}
              >
                Create
              </Button>
            </div>
          </form>
        </div>
      )}

      {/* Variable View/Edit Modal */}
      <Modal
        opened={!!selectedVariable && !!modalMode}
        onClose={closeVariableModal}
        withCloseButton={false}
        size="lg"
      >
        {selectedVariable && modalMode === "view" && (
          <>
            <Group gap="sm" mb="md">
              <Text size="xl" fw={700}>
                {selectedVariable.key || "Comment"}
              </Text>
              {selectedVariable.is_commented && selectedVariable.key !== "" && (
                <Badge variant="light" color="gray">
                  Commented out
                </Badge>
              )}
            </Group>
            {selectedVariable.open_rotation_request && (
              <Alert
                color="orange"
                mb="md"
                title="Needs rotation"
                icon={<FontAwesomeIcon icon={faRotate} />}
              >
                <Text size="sm">
                  {selectedVariable.open_rotation_request.reason}
                </Text>
                <Text size="xs" c="dimmed" mt={4}>
                  Flagged by{" "}
                  {requesterName(selectedVariable.open_rotation_request)} on{" "}
                  {new Date(
                    selectedVariable.open_rotation_request.created_at,
                  ).toLocaleDateString()}
                  . Saving a new value clears this flag.
                </Text>
                {canDismissRotation && (
                  <Button
                    size="compact-xs"
                    variant="subtle"
                    color="gray"
                    mt="xs"
                    onClick={() => setDismissTarget(selectedVariable)}
                  >
                    Dismiss as false positive
                  </Button>
                )}
              </Alert>
            )}
            <div className="border-t border-gray-200 dark:border-gray-700">
              {selectedVariable.key !== "" && (
                <>
                  <div className="flex items-center gap-4 border-b border-gray-100 py-5 dark:border-gray-800">
                    <label className="w-16 shrink-0 text-sm font-bold text-gray-700 dark:text-gray-300">
                      Key
                    </label>
                    <TextInput
                      value={selectedVariable.key}
                      readOnly
                      className="flex-1"
                      variant="filled"
                    />
                    <CopyIconButton
                      value={selectedVariable.key}
                      label="Copy key"
                    />
                  </div>
                </>
              )}
              <div className="flex items-start gap-4 py-5">
                <label className="mt-2 w-16 shrink-0 text-sm font-bold text-gray-700 dark:text-gray-300">
                  Value
                </label>
                <Textarea
                  value={selectedVariable.latest_version?.value ?? ""}
                  readOnly
                  className="flex-1"
                  variant="filled"
                  autosize
                  minRows={1}
                  maxRows={20}
                  styles={{
                    input: {
                      fontFamily: "var(--mantine-font-family-monospace)",
                    },
                  }}
                />
                <CopyIconButton
                  value={selectedVariable.latest_version?.value ?? ""}
                  label="Copy value"
                />
              </div>
            </div>
            <div className="flex items-center justify-between border-t border-gray-200 pt-4 dark:border-gray-700">
              <Button variant="outline" onClick={closeVariableModal}>
                Close
              </Button>
              <Group gap="xs">
                {selectedVariable.key !== "" &&
                  !selectedVariable.open_rotation_request && (
                    <Button
                      variant="subtle"
                      color="orange"
                      leftSection={<FontAwesomeIcon icon={faRotate} />}
                      onClick={() =>
                        setFlagTarget({
                          kind: "variable",
                          variable: {
                            id: selectedVariable.id,
                            key: selectedVariable.key,
                            looks_secret: selectedVariable.looks_secret,
                            open_rotation_request: null,
                          },
                        })
                      }
                    >
                      Flag for rotation
                    </Button>
                  )}
                <Button
                  leftSection={<FontAwesomeIcon icon={faPencil} />}
                  onClick={switchToEdit}
                >
                  Edit
                </Button>
              </Group>
            </div>
          </>
        )}

        {selectedVariable && modalMode === "edit" && (
          <>
            <Text size="xl" fw={700} mb="md">
              Edit {selectedVariable.key || "comment"}
            </Text>
            <div className="border-t border-gray-200 dark:border-gray-700">
              {selectedVariable.key !== "" && (
                <>
                  <div className="flex items-center gap-4 border-b border-gray-100 py-5 dark:border-gray-800">
                    <label className="w-16 shrink-0 text-sm font-bold text-gray-700 dark:text-gray-300">
                      Key
                    </label>
                    <TextInput
                      value={editKey}
                      onChange={(e) => setEditKey(e.currentTarget.value)}
                      className="flex-1"
                      error={
                        editKeyConflict
                          ? "Another active variable already uses this key."
                          : pageErrors?.key
                      }
                    />
                  </div>
                </>
              )}
              <div className="flex items-start gap-4 py-5">
                <label className="mt-2 w-16 shrink-0 text-sm font-bold text-gray-700 dark:text-gray-300">
                  Value
                </label>
                <div className="flex flex-1 flex-col gap-2">
                  <div className="flex items-start gap-2">
                    <Textarea
                      value={editValue}
                      onChange={(e) => setEditValue(e.currentTarget.value)}
                      className="flex-1"
                      autosize
                      minRows={1}
                      maxRows={20}
                      styles={{
                        input: {
                          fontFamily: "var(--mantine-font-family-monospace)",
                        },
                      }}
                    />
                    {selectedVariable.versions.length > 1 && (
                      <ActionIcon
                        variant="default"
                        size="lg"
                        onClick={() => {
                          setRollbackVariable(selectedVariable);
                        }}
                        aria-label="Version history"
                      >
                        <FontAwesomeIcon
                          icon={faRotateLeft}
                          className="size-4"
                        />
                      </ActionIcon>
                    )}
                  </div>
                  {/* The generator matches the saved key, so it hides while the key is being renamed. */}
                  {selectedVariable.key !== "" &&
                    editKey === selectedVariable.key && (
                      <ValueGenerator
                        generator={selectedVariable.generator}
                        variableId={selectedVariable.id}
                        onGenerate={setEditValue}
                        onSaved={closeVariableModal}
                      />
                    )}
                </div>
              </div>
              {selectedVariable.key !== "" && (
                <>
                  <div className="border-t border-gray-100 py-5 dark:border-gray-800">
                    <Switch
                      checked={editCommented}
                      onChange={(e) =>
                        setEditCommented(e.currentTarget.checked)
                      }
                      label="Commented out"
                      description="Kept in the .env file as a comment and left out of what apps receive."
                    />
                  </div>
                </>
              )}
            </div>
            <div className="flex items-center justify-between border-t border-gray-200 pt-4 dark:border-gray-700">
              <Group gap="xs">
                <Button
                  variant="outline"
                  leftSection={<FontAwesomeIcon icon={faChevronLeft} />}
                  onClick={switchToView}
                >
                  Back
                </Button>
                <ActionIcon
                  variant="filled"
                  color="red"
                  size="lg"
                  onClick={() => setDeleteVariable(selectedVariable)}
                  aria-label="Delete variable"
                >
                  <FontAwesomeIcon icon={faTrash} />
                </ActionIcon>
              </Group>
              <Button
                onClick={handleEditVariable}
                loading={saving}
                disabled={editKeyConflict}
                leftSection={<FontAwesomeIcon icon={faCheck} />}
              >
                Save
              </Button>
            </div>
          </>
        )}
      </Modal>

      {/* Bulk Edit Modal */}
      <Modal
        opened={bulkOpened}
        onClose={closeBulk}
        title="Bulk Edit Variables"
        size="lg"
      >
        <Stack>
          <Text size="sm" c="dimmed">
            {bulkJsonMode
              ? "Edit nested JSON (e.g. for appsettings.json). Saved as flat .NET-style keys using __ separators. // comments are kept."
              : "Edit all variables as a .env file. Commented-out lines like # KEY=value are kept. Changes will be saved when you click Save."}
          </Text>
          {bulkSaveError && (
            <Text size="sm" c="red">
              {bulkSaveError}
            </Text>
          )}
          {(bulkJsonError || bulkJsonParseError) && (
            <Text size="sm" c="red">
              {bulkJsonError ?? bulkJsonParseError}
            </Text>
          )}
          <div className="overflow-hidden rounded-md border border-gray-200 dark:border-gray-700">
            {bulkJsonMode ? (
              <CodeMirror
                value={bulkJsonContent}
                onChange={setBulkJsonContent}
                extensions={[javascript({ jsx: false })]}
                theme={oneDark}
                minHeight="300px"
                maxHeight="500px"
                basicSetup={{
                  lineNumbers: true,
                  foldGutter: true,
                  highlightActiveLine: true,
                  bracketMatching: true,
                }}
              />
            ) : (
              <CodeMirror
                value={bulkContent}
                onChange={(value) => {
                  setBulkContent(value);
                  setBulkSaveError(null);
                }}
                extensions={[envLanguage]}
                theme={oneDark}
                minHeight="300px"
                maxHeight="500px"
                basicSetup={{
                  lineNumbers: true,
                  foldGutter: false,
                  highlightActiveLine: true,
                  bracketMatching: false,
                }}
              />
            )}
          </div>
          <Group justify="space-between">
            <Group gap="sm">
              {jsonModeEnabled && (
                <Switch
                  checked={bulkJsonMode}
                  onChange={(e) => toggleBulkJsonMode(e.currentTarget.checked)}
                  label="JSON mode"
                />
              )}
              <CopyButton value={bulkJsonMode ? bulkJsonContent : bulkContent}>
                {({ copied, copy }) => (
                  <Button
                    variant="subtle"
                    size="xs"
                    leftSection={
                      <FontAwesomeIcon icon={copied ? faCheck : faClipboard} />
                    }
                    onClick={copy}
                    color={copied ? "teal" : undefined}
                  >
                    {copied ? "Copied!" : "Copy"}
                  </Button>
                )}
              </CopyButton>
            </Group>
            <Group>
              <Button variant="outline" onClick={closeBulk}>
                Cancel
              </Button>
              <Button
                onClick={handleBulkSaveAttempt}
                loading={saving}
                disabled={
                  bulkJsonMode
                    ? !bulkJsonContent.trim() || !bulkJsonValid
                    : !bulkContent.trim()
                }
                leftSection={<FontAwesomeIcon icon={faCheck} />}
              >
                Save
              </Button>
            </Group>
          </Group>
        </Stack>
      </Modal>

      {/* Production Bulk Edit Confirmation */}
      <Modal
        opened={bulkConfirmOpen}
        onClose={() => setBulkConfirmOpen(false)}
        withCloseButton={false}
        centered
      >
        <div className="flex gap-4 p-2">
          <div className="flex size-12 shrink-0 items-center justify-center rounded-full bg-yellow-100">
            <svg
              className="size-6 text-yellow-600"
              fill="none"
              viewBox="0 0 24 24"
              strokeWidth={1.5}
              stroke="currentColor"
            >
              <path
                strokeLinecap="round"
                strokeLinejoin="round"
                d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z"
              />
            </svg>
          </div>
          <div>
            <Text size="lg" fw={700}>
              You're editing Production
            </Text>
            <Text size="sm" c="dimmed" mt={4}>
              You are about to bulk edit variables in the{" "}
              <strong>{currentEnv?.label}</strong> environment for{" "}
              <strong>{app.name}</strong>. Are you sure you want to continue?
            </Text>
          </div>
        </div>
        <Group
          justify="flex-end"
          mt="lg"
          className="border-t border-gray-200 pt-4 dark:border-gray-700"
        >
          <Button variant="outline" onClick={() => setBulkConfirmOpen(false)}>
            Cancel
          </Button>
          <Button
            color="red"
            onClick={() => executeBulkSave()}
            loading={saving}
          >
            Yes, save changes
          </Button>
        </Group>
      </Modal>

      {/* Import Modal */}
      <Modal
        opened={importOpened}
        onClose={closeImport}
        title="Import Variables"
        size="lg"
      >
        <Stack>
          <Text size="sm" c="dimmed">
            Paste the contents of a .env file below. Existing variables will be
            updated with new values. If a key is set more than once, the last
            one wins.
          </Text>
          <Textarea
            label="Environment Variables"
            placeholder={"DB_HOST=localhost\nDB_PORT=3306\nDB_NAME=myapp"}
            value={importContent}
            onChange={(e) => setImportContent(e.currentTarget.value)}
            autosize
            minRows={8}
          />
          <input
            type="file"
            ref={fileInputRef}
            accept=".env,.txt"
            onChange={handleFileUpload}
            className="hidden"
          />
          <Button
            variant="outline"
            onClick={() => fileInputRef.current?.click()}
            leftSection={<FontAwesomeIcon icon={faUpload} />}
          >
            Upload .env file
          </Button>
          <Group justify="flex-end">
            <Button variant="outline" onClick={closeImport}>
              Cancel
            </Button>
            <Button
              onClick={handleImport}
              loading={saving}
              disabled={!importContent.trim()}
            >
              Import
            </Button>
          </Group>
        </Stack>
      </Modal>

      {/* Rollback Modal */}
      <Modal
        opened={!!rollbackVariable}
        onClose={() => setRollbackVariable(null)}
        title={`Rollback ${rollbackVariable?.key || "comment"}`}
        size="lg"
      >
        <Stack>
          <Text size="sm" c="dimmed">
            Select a previous version to restore:
          </Text>
          {rollbackVariable?.versions.map((version, index) => (
            <div
              key={version.id}
              className="rounded border border-gray-200 p-3 dark:border-gray-700"
            >
              <Group justify="space-between" align="flex-start">
                <div className="min-w-0 flex-1">
                  <Group gap="xs" align="center">
                    <Text size="xs" c="dimmed">
                      {new Date(version.created_at).toLocaleString()}
                    </Text>
                    {version.user && (
                      <Text size="xs" c="dimmed">
                        by{" "}
                        <Text span fw={500} size="xs">
                          {version.user.first_name} {version.user.last_name}
                        </Text>
                      </Text>
                    )}
                    {index === 0 && (
                      <Badge size="xs" color="blue">
                        Current
                      </Badge>
                    )}
                  </Group>
                  <Code block mt={4} className="text-xs">
                    {version.value}
                  </Code>
                </div>
                {index > 0 && (
                  <Button
                    size="xs"
                    variant="subtle"
                    onClick={() => handleRollback(version.id)}
                    loading={saving}
                  >
                    Restore
                  </Button>
                )}
              </Group>
            </div>
          ))}
        </Stack>
      </Modal>

      {/* Delete Variable Confirmation */}
      <Modal
        opened={!!deleteVariable}
        onClose={() => setDeleteVariable(null)}
        withCloseButton={false}
        centered
      >
        <div className="flex gap-4 p-2">
          <div className="flex size-12 shrink-0 items-center justify-center rounded-full bg-red-100">
            <svg
              className="size-6 text-red-600"
              fill="none"
              viewBox="0 0 24 24"
              strokeWidth={1.5}
              stroke="currentColor"
            >
              <path
                strokeLinecap="round"
                strokeLinejoin="round"
                d="M12 9v3.75m-9.303 3.376c-.866 1.5.217 3.374 1.948 3.374h14.71c1.73 0 2.813-1.874 1.948-3.374L13.949 3.378c-.866-1.5-3.032-1.5-3.898 0L2.697 16.126ZM12 15.75h.007v.008H12v-.008Z"
              />
            </svg>
          </div>
          <div>
            <Text size="lg" fw={700}>
              Delete this variable
            </Text>
            <Text size="sm" c="dimmed" mt={4}>
              Are you sure you want to delete{" "}
              {deleteVariable?.key || "this comment"}? This action is permanent.
            </Text>
          </div>
        </div>
        <Group
          justify="flex-end"
          mt="lg"
          className="border-t border-gray-200 pt-4 dark:border-gray-700"
        >
          <Button variant="outline" onClick={() => setDeleteVariable(null)}>
            Cancel
          </Button>
          <Button color="red" onClick={handleDeleteVariable} loading={saving}>
            Confirm
          </Button>
        </Group>
      </Modal>

      <WarningsModal
        opened={pendingWarnings.length > 0}
        warnings={pendingWarnings}
        onCancel={closeWarningsModal}
        onConfirm={confirmWarnings}
        onGenerateAppKey={handleGenerateAppKey}
        loading={warningsLoading}
      />

      <FlagRotationModal
        target={flagTarget}
        onClose={() => setFlagTarget(null)}
      />

      <DismissRotationModal
        request={dismissTarget?.open_rotation_request ?? null}
        variableKey={dismissTarget?.key ?? ""}
        onClose={() => setDismissTarget(null)}
      />
    </>
  );
}

AppShow.layout = {
  breadcrumbs: [
    { title: "Apps", href: "/apps" },
    { title: "App Details", href: "#" },
  ],
};
