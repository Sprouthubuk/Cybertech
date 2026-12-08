// Which admin pages each permission unlocks (the API enforces the same rules; this just keeps people
// out of pages whose buttons would all be refused, and tidies the menu).
const PAGES: [RegExp, string][] = [
  [/^\/admin\/reports/, 'reports'],
  [/^\/admin\/competitions\/new/, 'drops'],
  [/^\/admin\/competitions\/\d+/, 'drops'],
  [/^\/admin\/promos/, 'promos'],
  [/^\/admin\/settings/, 'settings'],
  [/^\/admin\/content/, 'content'],
  [/^\/admin\/waitlist/, 'waitlist'],
  [/^\/admin\/staff/, 'staff'],
  [/^\/admin\/audit/, 'audit'],
];

export function pageAbility(path: string): string {
  if (path.startsWith('/admin/security')) return 'view';
  return PAGES.find(([re]) => re.test(path))?.[1] ?? 'view';
}

export function can(user: { permissions?: string[] } | null | undefined, ability: string): boolean {
  return !!user?.permissions?.includes(ability);
}
