import { http } from './http';

/** The diagnostics report. `confirm` is always sent: the route refuses without it. */
export const downloadDiagnostics = () =>
	http.post( '/diagnostics', { confirm: true } );
