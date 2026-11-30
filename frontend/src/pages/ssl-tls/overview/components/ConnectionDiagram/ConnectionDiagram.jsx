import classNames from 'classnames';
import {
	ArrowHeadIcon,
	BrowserSSLIcon,
	LockIcon,
	MedalIcon,
	OriginServerIcon,
	TMSSLIcon,
} from 'assets/icons';
import { __ } from 'lib/i18n';
import { SSL_TLS_ENCRYPTION_MODES } from '../../constants';
import styles from './connection-diagram.module.css';

// Which connection hops are encrypted (show the lock connector) per mode, plus
// whether the origin is validated (medal). Off encrypts nothing; flexible
// encrypts only browser↔Trafficmind; full/strict encrypt both hops.
const SEGMENTS_BY_MODE = {
	[ SSL_TLS_ENCRYPTION_MODES.FLEXIBLE ]: {
		browserToTm: true,
		tmToOrigin: false,
		strict: false,
	},
	[ SSL_TLS_ENCRYPTION_MODES.FULL ]: {
		browserToTm: true,
		tmToOrigin: true,
		strict: false,
	},
	[ SSL_TLS_ENCRYPTION_MODES.FULL_STRICT ]: {
		browserToTm: true,
		tmToOrigin: true,
		strict: true,
	},
};

const DEFAULT_SEGMENTS = {
	browserToTm: false,
	tmToOrigin: false,
	strict: false,
};

// An encrypted hop carries the padlock between its two lines; an unencrypted one
// is the same hop in grey without it, so the nodes keep their places.
const Connector = ( { locked } ) => (
	<span
		className={ classNames(
			styles.connector,
			locked && styles.connectorLocked
		) }
		aria-hidden="true"
	>
		<span className={ styles.line } />
		{ locked && (
			<span className={ styles.lock }>
				<LockIcon />
			</span>
		) }
		<span className={ styles.line } />
		<ArrowHeadIcon className={ styles.arrow } />
	</span>
);

const Node = ( { icon, label } ) => (
	<div className={ styles.node }>
		{ icon }
		<span className={ styles.label }>{ label }</span>
	</div>
);

const ConnectionDiagram = ( { mode } ) => {
	const segments = SEGMENTS_BY_MODE[ mode ] ?? DEFAULT_SEGMENTS;

	return (
		<div className={ styles.diagram }>
			<Node icon={ <BrowserSSLIcon /> } label={ __( 'Browser' ) } />
			<Connector locked={ segments.browserToTm } />
			<Node icon={ <TMSSLIcon /> } label={ __( 'Trafficmind' ) } />
			<Connector locked={ segments.tmToOrigin } />
			<Node
				icon={
					<span className={ styles.originWrap }>
						<OriginServerIcon />
						{ segments.strict && (
							<MedalIcon className={ styles.medal } />
						) }
					</span>
				}
				label={ __( 'Origin server' ) }
			/>
		</div>
	);
};

export default ConnectionDiagram;
