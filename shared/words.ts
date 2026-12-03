/**
 * The words people see for the same thing in every place: the board, the ticket, the feedback
 * button (widget) and the server's settings page. Change a word here and every screen follows.
 * Imported by `dashboard/` and `widget/`; the PHP side mirrors VISIBILITY_WORDS in
 * the settings page note in Eh_Feedback_Admin ("Internal").
 */

/** Next-step tasks (server: Eh_Feedback_Board::NEXT_ACTIONS). One word each. */
export const ACTION_WORDS = {
  fix: 'Fix',
  check: 'Check',
  reply: 'Reply',
  decide: 'Decide',
  write: 'Write',
  review: 'Review',
  plan: 'Plan',
} as const;

/** What every "To do" picker offers (board and feedback button). The other words stay valid for older tickets. Server: Eh_Feedback_Board::NEXT_ACTION_CHOICES. */
export const ACTION_CHOICES = ['fix', 'reply', 'review', 'decide'] as const;

/** Who can see a ticket or comment ('members' = only the agency's own people). */
export const VISIBILITY_WORDS = {
  members: 'Internal',
  client: 'Client can see',
} as const;

/** The order every "Who can see it" picker uses. */
export const VISIBILITY_ORDER = ['members', 'client'] as const;
