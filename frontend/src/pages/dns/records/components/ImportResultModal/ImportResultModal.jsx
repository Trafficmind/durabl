import { __, sprintf } from 'lib/i18n';
import { DataTable } from 'components/DataTable';
import styles from './styles.module.css';

const COLUMNS = [
	{
		key: 'type',
		header: __( 'Type' ),
		track: 'max-content',
		render: ( item ) => item.type,
	},
	{
		key: 'name',
		header: __( 'Name' ),
		track: 'max-content',
		render: ( item ) => item.name,
	},
	{
		key: 'error',
		header: __( 'Error' ),
		render: ( item ) => item.error,
	},
];

/**
 * The import's outcome: how many records were created and failed, and the
 * failed ones with the error each got.
 *
 * @param {Object} props
 * @param {number} [props.createdCount]  records the import created
 * @param {Array}  [props.failedRecords] `{ type, name, error }[]`
 */
export const ImportResultContent = ( { createdCount, failedRecords } ) => (
	<>
		<p className={ styles.summary }>
			{ createdCount !== undefined && (
				<span>
					{ sprintf(
						/* translators: %d: number of imported records */
						__( 'Created: %d' ),
						createdCount
					) }
				</span>
			) }
			{ failedRecords?.length > 0 && (
				<span>
					{ sprintf(
						/* translators: %d: number of records that failed to import */
						__( 'Failed: %d' ),
						failedRecords.length
					) }
				</span>
			) }
		</p>
		{ failedRecords?.length > 0 && (
			<DataTable
				bare
				frameless
				variant="ruled"
				columns={ COLUMNS }
				rows={ failedRecords }
			/>
		) }
	</>
);
