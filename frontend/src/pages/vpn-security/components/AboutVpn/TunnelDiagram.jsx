import { Fragment } from '@wordpress/element';
import classNames from 'classnames';

import { __ } from 'lib/i18n';
import {
	ApexGuardMarkIcon,
	GlobeLucideIcon,
	MonitorSmartphoneIcon,
	ServerIcon,
} from 'assets/icons';

import styles from './styles.module.css';

// The stage glyphs' line: 2.6 on the frame's 48px tiles.
const GLYPH = { size: 48, strokeWidth: 1.3 };

/**
 * Devices → encrypted tunnel → ApexGuard servers → the internet (Figma
 * 13446:128240), each stage named under it. The legs up to the servers are
 * the tunnel's dashed green line, the last one a plain line. One image to
 * assistive technology, described in a sentence.
 */
export const TunnelDiagram = () => {
	const stages = [
		{
			key: 'devices',
			text: __( 'Your devices' ),
			glyph: <MonitorSmartphoneIcon { ...GLYPH } />,
		},
		{
			key: 'tunnel',
			text: __( 'Encrypted tunnel' ),
			glyph: <ApexGuardMarkIcon size={ 42 } />,
			round: true,
		},
		{
			key: 'servers',
			text: __( 'ApexGuard VPN servers' ),
			glyph: <ServerIcon { ...GLYPH } />,
		},
		{
			key: 'internet',
			text: __( 'Internet' ),
			glyph: <GlobeLucideIcon { ...GLYPH } />,
			open: true,
		},
	];

	return (
		<div
			className={ styles.diagram }
			role="img"
			aria-label={ __(
				'Office devices connect through an encrypted ApexGuard tunnel to ApexGuard VPN servers, which then reach the internet.'
			) }
		>
			{ stages.map( ( stage, index ) => (
				<Fragment key={ stage.key }>
					{ index > 0 && (
						<span
							className={ classNames(
								styles.link,
								stage.open && styles.linkOpen
							) }
						/>
					) }
					<span
						className={ classNames(
							styles.tile,
							stage.round && styles.tileRound
						) }
					>
						{ stage.glyph }
					</span>
				</Fragment>
			) ) }
			{ stages.map( ( stage ) => (
				<span key={ stage.key } className={ styles.labelCell }>
					<span className={ styles.label }>{ stage.text }</span>
				</span>
			) ) }
		</div>
	);
};
