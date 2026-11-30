import { __ } from 'lib/i18n';
import { CloudUploadIcon, DatabaseLucideIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { Checkbox } from 'components/Checkbox';
import { PageCard } from 'components/PageCard';
import MultiSelect from 'components/MultiSelect';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { boardStroke } from '../../../lib/iconStroke';
import { CHOICE_FIELD_PROPS } from '../AllChoiceValue';
import { useDatabaseBackup } from './hooks/useDatabaseBackup';
import styles from './styles.module.css';

// The board draws the button icons at 16px with a 1.3px line.
const ICON = 16;
const STROKE = boardStroke( ICON );

// Tables to include as the board draws the field: 44px tall, 12px inside its
// 8px-rounded border, a 16/20 value. The rest is the shared field's.
const TABLES_FIELD_PROPS = {
	...CHOICE_FIELD_PROPS,
	styles: {
		...CHOICE_FIELD_PROPS.styles,
		control: { height: 44, paddingLeft: 12 },
		valueContainer: {
			...CHOICE_FIELD_PROPS.styles.valueContainer,
			fontSize: 16,
			lineHeight: '20px',
		},
		dropdownIndicator: { padding: '0 12px 0 0' },
		option: { fontSize: 16 },
	},
};

/**
 * Tools → Database's Database backup card (Figma 10479:119853): when the last
 * copy was taken, when the next one is due and how large the database is,
 * Upload backup and Back up now, and the options of a copy.
 */
export const DatabaseBackup = () => {
	const {
		stats,
		tableOptions,
		tablesValue,
		onTablesChange,
		isTableChosen,
		tablesLoading,
		compress,
		toggleCompress,
		skipLogs,
		toggleSkipLogs,
		backingUp,
		backUpDisabled,
		handleBackUp,
		uploading,
		uploadDisabled,
		uploadLabel,
		fileInputRef,
		openFilePicker,
		handleFileChange,
	} = useDatabaseBackup();

	return (
		<PageCard
			title={ __( 'Database backup' ) }
			subtitle={ __(
				'Create a database backup that you can restore later'
			) }
			contentClassName={ styles.content }
		>
			<div className={ styles.summary }>
				<div className={ styles.stats }>
					{ stats.map( ( stat ) => (
						<div key={ stat.key } className={ styles.stat }>
							<span className={ styles.statLabel }>
								{ stat.label }
							</span>
							<span className={ styles.statValue }>
								{ stat.value }
							</span>
						</div>
					) ) }
				</div>
				<div className={ styles.actions }>
					<Button
						variant="secondary"
						icon={
							<CloudUploadIcon
								width={ ICON }
								height={ ICON }
								strokeWidth={ STROKE }
							/>
						}
						loading={ uploading }
						disabled={ uploadDisabled }
						onClick={ openFilePicker }
					>
						{ uploadLabel }
					</Button>
					<input
						ref={ fileInputRef }
						type="file"
						accept=".sql,.gz,.zip"
						className={ styles.fileInput }
						tabIndex={ -1 }
						aria-hidden="true"
						onChange={ handleFileChange }
					/>
					<Button
						icon={
							<DatabaseLucideIcon
								size={ ICON }
								strokeWidth={ STROKE }
							/>
						}
						loading={ backingUp }
						disabled={ backUpDisabled }
						onClick={ handleBackUp }
					>
						{ __( 'Back up now' ) }
					</Button>
				</div>
			</div>
			<div className={ styles.options }>
				<div className={ styles.tables }>
					<TruncatedLabel
						bare
						className={ styles.label }
						id="tm-backup-tables"
						text={ __( 'Tables to include' ) }
					/>
					<MultiSelect
						{ ...TABLES_FIELD_PROPS }
						options={ tableOptions }
						value={ tablesValue }
						onChange={ onTablesChange }
						isLoading={ tablesLoading }
						isClearable={ false }
						isOptionSelected={ isTableChosen }
						aria-labelledby="tm-backup-tables"
					/>
				</div>
				<div className={ styles.checks }>
					{ /* eslint-disable-next-line jsx-a11y/label-has-associated-control -- the Checkbox renders the input inside the label */ }
					<label className={ styles.check }>
						<Checkbox
							solid
							checked={ compress }
							onChange={ toggleCompress }
						/>
						{ __( 'Compress the backup file (.sql.gz)' ) }
					</label>
					{ /* eslint-disable-next-line jsx-a11y/label-has-associated-control -- the Checkbox renders the input inside the label */ }
					<label className={ styles.check }>
						<Checkbox
							solid
							checked={ skipLogs }
							onChange={ toggleSkipLogs }
						/>
						{ __( 'Skip log and cache tables' ) }
					</label>
				</div>
			</div>
		</PageCard>
	);
};
