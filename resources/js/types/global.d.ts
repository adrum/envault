import type { Auth } from "@/types/auth";
import "@inertiajs/core";
import type { Session } from "./session";

declare module "@inertiajs/core" {
  export interface InertiaConfig {
    sharedPageProps: {
      name: string;
      /** The Envault release this server runs, e.g. 3.12.0, or "dev". */
      version: string;
      auth: Auth;
      session: Session;
      query: Record<string, string | undefined>;
      sidebarOpen: boolean;
      can: {
        administrate: boolean;
      };
      features: {
        jsonMode: boolean;
      };
      flash: {
        newToken?: string;
      };
      [key: string]: unknown;
    };
  }
}
