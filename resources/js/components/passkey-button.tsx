import { faKey } from "@fortawesome/free-solid-svg-icons";
import { FontAwesomeIcon } from "@fortawesome/react-fontawesome";
import { usePage } from "@inertiajs/react";
import { usePasskeyVerify } from "@laravel/passkeys/react";
import { Button } from "@mantine/core";

export default function PasskeyButton() {
  const page = usePage();
  const { verify, isLoading, error, isSupported } = usePasskeyVerify({
    autofill: false,
    onSuccess: (response) => {
      if (response.redirect) {
        window.location.href = response.redirect;
      }
    },
  });

  return (
    <>
      {page.props.canUsePasskeys && isSupported && (
        <div className="grid gap-2">
          <Button
            loading={isLoading}
            variant="outline"
            size="md"
            fullWidth
            type="button"
            leftSection={<FontAwesomeIcon icon={faKey} />}
            onClick={() => verify()}
          >
            Sign in with passkey
          </Button>
          {error && <p className="text-sm text-red-600">{error}</p>}
        </div>
      )}
    </>
  );
}
