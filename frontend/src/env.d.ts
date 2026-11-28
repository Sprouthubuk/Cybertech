/// <reference types="astro/client" />
declare namespace App {
  interface Locals {
    user: import('./lib/types').User | null;
    token: string | null;
    settings: Record<string, any>;
  }
}
