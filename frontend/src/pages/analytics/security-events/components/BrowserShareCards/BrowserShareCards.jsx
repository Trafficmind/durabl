import { __ } from 'lib/i18n';

import { DataTable } from 'components/DataTable';
import { OthersIcon } from 'components/OthersIcon';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { useBrowserShareCards } from './hooks/useBrowserShareCards';

import styles from './styles.module.css';

/**
 * Browser cards (Figma 8807:102513): the five browsers with the most threats
 * and their share, the rest summed under "Others", as a two-column table.
 * @param {Object} root0
 * @param {string} root0.period page-level selected period.
 * @param {string} root0.basis  basis for the card.
 */
export const BrowserShareCards = ( { period, basis } ) => {
	const { rows, unavailable } = useBrowserShareCards( { period } );

	const columns = [
		{
			key: 'browser',
			header: __( 'Browser' ),
			className: styles.colBrowser,
			render: ( row ) => (
				<>
					{ row.other ? (
						<OthersIcon />
					) : (
						<img
							src={ row.iconUrl }
							alt=""
							width={ 22 }
							height={ 22 }
						/>
					) }
					<TruncatedLabel
						bare
						className={ styles.name }
						text={ row.label }
					/>
				</>
			),
		},
		{
			key: 'share',
			header: __( 'Share' ),
			className: styles.colShare,
			track: 'max-content',
			render: ( row ) => row.shareText,
		},
	];

	return (
		<DataTable
			variant="compact"
			unavailable={ unavailable }
			className={ styles.content }
			title={ __( 'Browsers' ) }
			subtitle={ __( 'Compare requests by browser' ) }
			columns={ columns }
			rows={ rows }
			getRowKey={ ( row ) => row.key }
			basis={ basis }
		/>
	);
};
