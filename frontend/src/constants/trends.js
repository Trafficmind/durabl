// Values must match the platform's `TrendValue.direction` payload, which
// the Go backend emits in lower case ("up"/"down"/"same" — see
// pkg/charts/chart.go). Comparing against upper-case strings silently fell
// through to the "down" branch, turning every trend arrow red.
export const TREND_DIRECTION = {
	UP: 'up',
	DOWN: 'down',
	SAME: 'same',
};
