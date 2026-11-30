import { Badge } from 'components/Badge';
import { SEVERITY_META } from '../../constants';
import styles from '../../scan.module.css';

/**
 * Severity pill for the Scan Results table + CVE cards — the shared Badge base
 * (12px/600, 26px) tinted per severity. Label + tone come from the single
 * SEVERITY_META registry.
 * @param root0
 * @param root0.severity
 */
export const ScanSeverityBadge = ( { severity } ) => {
	const meta = SEVERITY_META[ severity ] ?? SEVERITY_META.low;
	return (
		<Badge className={ `${ styles.srSevBadge } ${ styles[ meta.tone ] }` }>
			{ meta.label }
		</Badge>
	);
};
