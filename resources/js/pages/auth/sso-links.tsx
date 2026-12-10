import AppLogoIcon from "@/components/app-logo-icon";
import PasskeyButton from "@/components/passkey-button";
import { useFormContext, usePage } from "@inertiajs/react";
import { Button, Divider } from "@mantine/core";

type LaravelPassportSso = false | { label: string; logo: string | null };
type OidcSso = { name: string; label: string; logo: string | null };

/**
 * The default SSO logo (config/services.php and config/oidc.php). As an
 * <img> it can only follow the system's dark mode, not Envault's, so it is
 * drawn inline instead, like the header logo.
 */
const DEFAULT_LOGO = "/images/sso.svg";

const SSOLogo = ({ logo }: { logo: string | null }) => {
  if (!logo) {
    return null;
  }

  if (logo === DEFAULT_LOGO || logo.endsWith(DEFAULT_LOGO)) {
    return <AppLogoIcon className="h-5 w-5" aria-hidden="true" />;
  }

  return (
    <img
      src={logo}
      alt=""
      className="h-5 w-5 object-contain"
      aria-hidden="true"
    />
  );
};

const SSOButton = ({
  href,
  label,
  logo,
}: {
  href: string;
  label: string;
  logo: string | null;
}) => (
  <Button
    component="a"
    href={href}
    variant="outline"
    size="md"
    fullWidth
    leftSection={logo ? <SSOLogo logo={logo} /> : undefined}
  >
    <span className="truncate">{label}</span>
  </Button>
);

/**
 * The ways to sign in other than the email form, shown above it: SSO, then
 * passkeys, then a divider leading into the form. Renders nothing when
 * neither is available.
 */
export const SignInOptions = () => {
  const form = useFormContext();
  const remember = form?.getData().remember ?? false;
  const { features, canUsePasskeys } = usePage<{
    features: { laravelPassportSso: LaravelPassportSso; oidcSso: OidcSso[] };
    canUsePasskeys?: boolean;
  }>().props;

  const { laravelPassportSso, oidcSso = [] } = features;
  const hasSso = Boolean(laravelPassportSso) || oidcSso.length > 0;
  const hasPasskeys =
    Boolean(canUsePasskeys) &&
    typeof window !== "undefined" &&
    "PublicKeyCredential" in window;

  if (!hasSso && !hasPasskeys) {
    return null;
  }

  const rememberParam = `?remember=${remember ? "1" : "0"}`;

  return (
    <div className="grid gap-6">
      {laravelPassportSso && (
        <SSOButton
          href={`/login/laravelpassport${rememberParam}`}
          label={laravelPassportSso.label}
          logo={laravelPassportSso.logo}
        />
      )}

      {oidcSso.map((connection) => (
        <SSOButton
          key={connection.name}
          href={`/login/oidc/${connection.name}${rememberParam}`}
          label={connection.label}
          logo={connection.logo}
        />
      ))}

      <PasskeyButton />

      <Divider
        label="Or continue with email"
        labelPosition="center"
        my="xs"
        styles={{
          label: { textTransform: "uppercase", letterSpacing: "0.02em" },
        }}
      />
    </div>
  );
};
