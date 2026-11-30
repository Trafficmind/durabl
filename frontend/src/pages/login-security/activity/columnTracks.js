// `DataTable`'s grid gap between two columns (`.grid` in its styles).
const COLUMN_GAP = 12;

// The last column of every table, the design's width: Log out in Logged-in users,
// Status in Login activity, Unlock in Blocked users. It is fixed, never as wide as
// its content: a last column that grows takes its width from the fractions, so
// every other column of that table moves and no longer lines up (a lockout reason
// under Status did that). A reason wraps inside it instead.
const END = 112;

/**
 * The column grid the three tables of the Activity tab share (Pages Edits 5):
 * Logged-in users, Blocked users and Login activity. Each table's columns start
 * where columns of Logged-in users start, and the last column of each is the
 * same fixed width — so the columns of the three cards line up at any width and
 * whatever their cells hold.
 *
 * A column that spans two of Logged-in users' tracks takes their fractions
 * together (`time`, `ipDevice`), and the gap between those two tracks is then
 * missing from the table. The table gives every missing gap to its last track
 * (`endAfterGap`, `endAfterTwoGaps`) so all three share one fraction size, and
 * pads each column after a missing gap by the gaps missing before it, so the
 * column's content starts where the column of Logged-in users does:
 * - Login activity's Date & time spans Logged in and Last active; Status takes
 *   `endAfterGap` and `.endCell` pads it back, so it starts where Log out does.
 * - Blocked users puts IP address on `user`, Username on `role`, Reason on
 *   `ipDevice` and Blocked until on `time`; Blocked until is padded by one gap,
 *   and Unlock takes `endAfterTwoGaps` and is padded by two.
 */
export const ACTIVITY_TRACKS = {
	user: 'minmax( 0, 3fr )',
	role: 'minmax( 0, 1.5fr )',
	ip: 'minmax( 0, 2fr )',
	device: 'minmax( 0, 2fr )',
	ipDevice: 'minmax( 0, 4fr )',
	time: 'minmax( 0, 3fr )',
	loggedIn: 'minmax( 0, 1.5fr )',
	lastActive: 'minmax( 0, 1.5fr )',
	end: `${ END }px`,
	endAfterGap: `${ END + COLUMN_GAP }px`,
	endAfterTwoGaps: `${ END + 2 * COLUMN_GAP }px`,
};

/**
 * Below this width the rows of the Activity tab's tables scroll sideways inside
 * their card rather than squeezing the columns. One value for all three: the
 * tracks line up only while the grids are as wide.
 */
export const ACTIVITY_SCROLL_MIN_WIDTH = 880;
