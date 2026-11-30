import classNames from 'classnames';
import { __ } from 'lib/i18n';

import { CloudIcon } from 'assets/icons';
import { Badge, BadgeTones } from 'components/Badge';
import { DataUnavailable } from 'components/DataUnavailable';
import { IconTile } from 'components/IconTile';
import { PageCard } from 'components/PageCard';
import { TruncatedLabel } from 'components/TruncatedLabel';

import cdnStyles from '../../../cdn.module.css';
import styles from './styles.module.css';

// Translated up front, so no ternary ever chooses between two `__()` calls.
const LOADING_TEXT = __( 'Loading…' );
const NO_HOST_TEXT = __( 'Assigned when CDN storage is created' );

/**
 * Where the installation's files are served from: a tile with the read-only
 * host of the CDN storage, then the custom domain tile passed as children. The
 * tile that serves files right now carries the "Active" pill. The storage
 * carries its own system host, so no connected domain is involved and the host
 * is not editable.
 *
 * @param {Object}  props
 * @param {string}  props.host             the storage host, '' while none exists
 * @param {boolean} props.loading          no read has answered yet
 * @param {boolean} props.unavailable      neither read could be completed
 * @param {boolean} props.customHostActive an active custom domain serves the files
 * @param {*}       [props.children]       the custom domain tile
 */
export const CdnHost = ( {
	host,
	loading,
	unavailable,
	customHostActive,
	children,
} ) => {
	let body = <p className={ styles.hint }>{ NO_HOST_TEXT }</p>;
	if ( host ) {
		body = <TruncatedLabel bare className={ styles.value } text={ host } />;
	} else if ( loading ) {
		body = <p className={ styles.hint }>{ LOADING_TEXT }</p>;
	} else if ( unavailable ) {
		body = <DataUnavailable />;
	}

	return (
		<PageCard
			contentClassName={ styles.card }
			title={ __( 'CDN domain' ) }
			subtitle={ __( 'CDN asset delivery address' ) }
			divided={ false }
		>
			<div className={ classNames( cdnStyles.inset, styles.tile ) }>
				<IconTile className={ cdnStyles.iconTile }>
					<CloudIcon size={ 20 } strokeWidth={ 1.56 } />
				</IconTile>
				<div className={ styles.main }>
					<span className={ styles.label }>{ __( 'CDN host' ) }</span>
					{ body }
				</div>
				{ host && ! customHostActive ? (
					<Badge
						tone={ BadgeTones.SUCCESS }
						className={ classNames(
							cdnStyles.badge,
							cdnStyles.badgeSuccess
						) }
					>
						{ __( 'Active' ) }
					</Badge>
				) : null }
			</div>
			{ children }
		</PageCard>
	);
};
