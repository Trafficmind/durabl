import styles from './styles.module.css';

/**
 * 8px colour dot — the shared marker for legends and status rows.
 * @param {Object} props
 * @param {string} props.color CSS colour
 */
export const StatusDot = ( { color } ) => (
	<span className={ styles.dot } style={ { background: color } } />
);
