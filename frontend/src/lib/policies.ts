// Where each policy page lives. Terms, privacy and cookies have short top-level addresses (agreed with
// Sprintlaw); the old /policies/<slug> addresses redirect to them. The rest stay under /policies/.
export const POLICY_PATHS: Record<string, string> = {
  terms: '/competition-terms',
  privacy: '/privacy',
  cookies: '/cookies',
  'website-terms': '/website-terms',
};
export const policyUrl = (slug: string) => POLICY_PATHS[slug] ?? `/policies/${slug}`;
export const POLICY_SLUGS = ['terms', 'privacy', 'cookies', 'website-terms', 'postal-entry', 'responsible-play', 'complaints'];
