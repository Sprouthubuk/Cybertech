export interface Tier { tier: string; tier_name: string; points: number; next_tier: string | null; next_tier_name: string | null; next_points: number | null; percent: number; pence_to_next: number }
export interface User {
  id: number; name: string; first_name: string | null; last_name: string | null; username: string | null; email: string; phone: string | null;
  date_of_birth: string | null; is_admin: boolean; admin_role?: string | null; permissions?: string[]; two_factor_enabled?: boolean; marketing_opt_in: boolean; sms_opt_in?: boolean; wallet_pence: number; tier: Tier;
  monthly_limit_pence: number | null; pending_limit_pence?: number | null; pending_limit_at?: string | null; spent_this_month_pence: number; cooling_off_until: string | null; self_excluded_until: string | null;
  discord_handle: string | null; delivery_address: Record<string, string> | null;
}
export interface Bundle { qty: number; price_pence: number; save_percent: number }
export interface InstantWinView { prize_name: string; prize_type: 'physical' | 'credit'; value_pence: number; image_url: string | null; won: boolean; winner: string | null; code: string | null }
export interface DrawView { seed_hash: string; seed: string | null; entries: number; drawn_at: string | null; winning_code: string | null; winning_number: number | null; winner: string | null; replay_url: string | null; verity_ref?: string | null }
export interface Competition {
  entry_limit?: number | null;
  earliest_close_at?: string | null;
  skill_correct_answer?: string | null;
  prize_cost_pence?: number | null;
  id: number; type: 'vault' | 'safe' | 'rapid' | 'free'; slug: string; title: string; subtitle: string | null; prize_name?: string | null; image_url: string | null;
  price_pence: number; max_tickets: number | null; sold: number; percent: number | null; bundles: Bundle[]; status: string;
  opens_at: string | null; opens_for_you_at: string | null; early_access_hours: number; gold_only: boolean; closes_at: string | null; draw_at: string | null; postal_cutoff_at?: string | null; postal_cutoff_custom_at?: string | null;
  block: null | 'closed' | 'gold_only' | 'locked' | 'sold_out'; featured: boolean; instant_wins_total: number | null; instant_wins_left: number | null;
  description?: string | null; gallery?: string[]; specs?: { k: string; v: string }[]; max_per_user?: number | null; skill_question?: string | null;
  skill_options?: string[]; cash_alternative_pence?: number | null; draw_method?: string; stream_url?: string | null; instant_wins?: InstantWinView[];
  my_tickets?: number; draw?: DrawView | null;
}
export interface TicketView {
  code: string; number: number; is_valid: boolean; revealed: boolean; created_at: string;
  competition: { id: number; title: string; slug: string; type: string; image_url: string | null; status: string; draw_at: string | null };
  instant_win: { prize_name: string; prize_type: string; value_pence: number; image_url: string | null } | null;
}
export interface Claim { id: number; prize_name: string; image_url: string | null; source: 'main' | 'instant'; status: string; code: string | null; competition: string | null; delivery_address: Record<string, string> | null; has_id_document: boolean; tracking_ref: string | null; photo_status: string; photo_url: string | null; photo_featured: boolean; winner: string | null; created_at: string; player_email?: string }
