import { AppColor } from "@/colors";
import {
  faArrowDownWideShort,
  faArrowRight,
  faArrowUpShortWide,
  faBoxesStacked,
  faChevronRight,
  faMagnifyingGlass,
} from "@fortawesome/free-solid-svg-icons";
import { FontAwesomeIcon } from "@fortawesome/react-fontawesome";
import { Head, Link, router, usePage } from "@inertiajs/react";
import {
  ActionIcon,
  Badge,
  Button,
  Group,
  Select,
  Text,
  TextInput,
  Tooltip,
} from "@mantine/core";
import { useState } from "react";

type Environment = {
  id: number;
  label: string;
  color: string;
};

type App = {
  id: number;
  name: string;
  variables_count: number;
  open_rotation_requests_count: number;
  environments: Environment[];
};

type PaginatedApps = {
  data: App[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
  from: number;
  to: number;
  links: { url: string | null; label: string; active: boolean }[];
};

type EnvironmentTypeOption = {
  id: number;
  name: string;
  color: string;
};

const SORT_OPTIONS = [
  { value: "name", label: "Name" },
  { value: "variables_count", label: "Variables" },
  { value: "created_at", label: "Date created" },
  { value: "updated_at", label: "Last updated" },
];

export default function AppsIndex({
  apps,
  search: initialSearch,
  environment_type: initialEnvType,
  environmentTypes = [],
  sort: initialSort,
  direction: initialDirection,
}: {
  apps: PaginatedApps;
  search: string;
  environment_type?: string;
  environmentTypes: EnvironmentTypeOption[];
  sort?: string;
  direction?: string;
}) {
  const { can } = usePage().props as any;
  const [search, setSearch] = useState(initialSearch || "");
  const [envTypeFilter, setEnvTypeFilter] = useState(initialEnvType || "");
  const [sort, setSort] = useState(initialSort || "name");
  const [direction, setDirection] = useState(initialDirection || "asc");
  const [newAppName, setNewAppName] = useState("");
  const [creating, setCreating] = useState(false);

  const applyFilters = (overrides: Record<string, string | undefined> = {}) => {
    const params = {
      search: search || undefined,
      environment_type: envTypeFilter || undefined,
      sort: sort || undefined,
      direction: direction || undefined,
      ...overrides,
    };
    // Remove empty values
    const filtered = Object.fromEntries(
      Object.entries(params).filter(([, v]) => v),
    );
    router.get("/apps", filtered, { preserveState: true, replace: true });
  };

  const handleSearch = (value: string) => {
    setSearch(value);
    applyFilters({ search: value || undefined });
  };

  const handleEnvFilter = (value: string | null) => {
    setEnvTypeFilter(value || "");
    applyFilters({ environment_type: value || undefined });
  };

  const handleSort = (value: string | null) => {
    const next = value || "name";
    setSort(next);
    applyFilters({ sort: next });
  };

  const toggleDirection = () => {
    const next = direction === "asc" ? "desc" : "asc";
    setDirection(next);
    applyFilters({ direction: next });
  };

  const handleCreate = (e: React.FormEvent) => {
    e.preventDefault();
    if (!newAppName.trim()) return;
    setCreating(true);
    router.post(
      "/apps",
      { name: newAppName },
      {
        onSuccess: () => {
          setNewAppName("");
          setCreating(false);
        },
        onError: () => setCreating(false),
      },
    );
  };

  return (
    <>
      <Head title="Apps" />

      <div className="overflow-hidden rounded-md bg-background shadow">
        {/* Search bar + environment filter — always visible */}
        <div className="border-b border-gray-200 px-4 py-5 sm:px-6 dark:border-gray-700">
          <div className="flex items-center justify-end gap-3">
            {environmentTypes.length > 1 && (
              <Select
                placeholder="All environments"
                data={environmentTypes.map((t) => ({
                  value: String(t.id),
                  label: t.name,
                }))}
                value={envTypeFilter || null}
                onChange={handleEnvFilter}
                clearable
                size="sm"
                w={180}
              />
            )}
            <Select
              data={SORT_OPTIONS}
              value={sort}
              onChange={handleSort}
              allowDeselect={false}
              size="sm"
              w={160}
              aria-label="Sort by"
            />
            <Tooltip
              label={direction === "asc" ? "Ascending" : "Descending"}
              withArrow
            >
              <ActionIcon
                variant="default"
                size="lg"
                onClick={toggleDirection}
                aria-label={`Sort direction: ${
                  direction === "asc" ? "ascending" : "descending"
                }`}
              >
                <FontAwesomeIcon
                  icon={
                    direction === "asc"
                      ? faArrowUpShortWide
                      : faArrowDownWideShort
                  }
                  className="size-4"
                />
              </ActionIcon>
            </Tooltip>
            <TextInput
              placeholder="Search..."
              leftSection={
                <FontAwesomeIcon
                  icon={faMagnifyingGlass}
                  className="size-4 text-gray-400"
                />
              }
              value={search}
              onChange={(e) => handleSearch(e.currentTarget.value)}
            />
          </div>
        </div>

        {/* App list */}
        <ul>
          {apps.data.length > 0 ? (
            apps.data.map((app, index) => (
              <li
                key={app.id}
                className={
                  index > 0
                    ? "border-t border-gray-200 dark:border-gray-700"
                    : ""
                }
              >
                <Link
                  href={`/apps/${app.id}`}
                  className="block transition-colors duration-150 hover:bg-gray-50 focus:bg-gray-100 focus:outline-none dark:hover:bg-gray-800"
                >
                  <div className="flex items-center px-4 py-4 sm:px-6">
                    <div className="min-w-0 flex-1">
                      <div className="flex items-center gap-2">
                        <Text
                          size="sm"
                          fw={500}
                          className="truncate text-primary!"
                        >
                          {app.name}
                        </Text>
                        {app.environments?.length > 0 && (
                          <Group gap={4} wrap="nowrap">
                            {app.environments.map((env) => (
                              <Badge
                                key={env.id}
                                size="xs"
                                variant="light"
                                color={env.color as AppColor}
                              >
                                {env.label}
                              </Badge>
                            ))}
                          </Group>
                        )}
                      </div>
                      <div className="mt-2 flex items-center">
                        <FontAwesomeIcon
                          icon={faBoxesStacked}
                          className="mr-1.5 size-4 shrink-0 text-gray-400"
                        />
                        <Text size="sm" c="dimmed" className="truncate">
                          {app.variables_count}{" "}
                          {app.variables_count === 1 ? "variable" : "variables"}
                        </Text>
                        {app.open_rotation_requests_count > 0 && (
                          <Badge
                            size="xs"
                            variant="filled"
                            color="orange"
                            ml="xs"
                          >
                            {app.open_rotation_requests_count} to rotate
                          </Badge>
                        )}
                      </div>
                    </div>
                    <FontAwesomeIcon
                      icon={faChevronRight}
                      className="size-4 text-gray-400"
                    />
                  </div>
                </Link>
              </li>
            ))
          ) : (
            <li className="px-4 py-4 sm:px-6">
              <Text size="sm" fw={500} c="dimmed">
                No results match this query.
              </Text>
            </li>
          )}
        </ul>

        {/* Pagination */}
        {apps.last_page > 1 && (
          <div className="flex items-center justify-between border-t border-gray-200 px-4 py-3 sm:px-6 dark:border-gray-700">
            <Text size="sm" c="dimmed">
              Showing {apps.from} to {apps.to} of {apps.total} results
            </Text>
            <div className="flex gap-2">
              {apps.links
                .filter(
                  (link) =>
                    link.label === "&laquo; Previous" ||
                    link.label === "Next &raquo;",
                )
                .map((link) => {
                  const label = link.label.includes("Previous")
                    ? "Previous"
                    : "Next";
                  return (
                    <Button
                      key={label}
                      variant="outline"
                      size="xs"
                      disabled={!link.url}
                      onClick={() =>
                        link.url &&
                        router.get(link.url, {}, { preserveState: true })
                      }
                    >
                      {label}
                    </Button>
                  );
                })}
            </div>
          </div>
        )}
      </div>

      {/* No apps warning for non-admins */}
      {!apps.total && !search && !envTypeFilter && !can.administrate && (
        <div className="rounded-md bg-yellow-50 p-4 shadow dark:bg-yellow-900/20">
          <div className="flex">
            <div className="ml-3">
              <h3 className="text-sm font-medium text-yellow-800 dark:text-yellow-200">
                No apps
              </h3>
              <div className="mt-2 text-sm text-yellow-700 dark:text-yellow-300">
                <p>
                  There are currently no apps here. Please ask an administrator
                  to create one for you.
                </p>
              </div>
            </div>
          </div>
        </div>
      )}

      {/* New app form (inline, for admins) */}
      {can.administrate && (
        <div className="mt-6">
          <div className="overflow-hidden rounded-md bg-background shadow">
            <div className="px-4 py-5 sm:px-6">
              <h3 className="text-lg leading-6 font-bold text-gray-900 dark:text-gray-100">
                New app
              </h3>
            </div>
            <div className="border-t border-gray-200 px-4 py-5 sm:px-6 dark:border-gray-700">
              <form onSubmit={handleCreate}>
                <div className="flex items-end gap-4">
                  <TextInput
                    placeholder="My Awesome App"
                    value={newAppName}
                    onChange={(e) => setNewAppName(e.currentTarget.value)}
                    className="flex-1"
                  />
                  <Button
                    type="submit"
                    loading={creating}
                    disabled={!newAppName.trim()}
                    rightSection={
                      <FontAwesomeIcon icon={faArrowRight} className="size-4" />
                    }
                  >
                    Continue
                  </Button>
                </div>
              </form>
            </div>
          </div>
        </div>
      )}
    </>
  );
}

AppsIndex.layout = {
  breadcrumbs: [{ title: "Apps", href: "/apps" }],
};
