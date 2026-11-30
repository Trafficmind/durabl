import { __ } from 'lib/i18n';
import { token } from 'lib/colors';

import { PageCard } from 'components/PageCard';
import { Toggle } from 'components/Toggle';
import { InfoToggle } from 'components/InfoToggle';
import { Checkbox } from 'components/Checkbox';
import { Select } from 'components/Select';
import { DisabledFieldset } from 'components/DisabledFieldset';
import {
	UnsavedChangesBar,
	UnsavedChangesProvider,
} from 'components/UnsavedChanges';
import {
	CssLogoIcon,
	JavascriptLogoIcon,
	AdobeFontsLogoIcon,
	ImageIcon,
	FileTextIcon,
} from 'assets/icons';
import {
	useCdnSettings,
	FILE_TYPE_OPTIONS,
	FOLDER_SCOPE_OPTIONS,
	INTERVAL_OPTIONS,
	RETRANSFER_INTERVAL_OPTIONS,
	LIMIT_OPTIONS,
} from './hooks/useCdnSettings';
import { PageToggle } from 'components/PageToggle';
import { TruncatedLabel } from 'components/TruncatedLabel';
import { clickableRowProps } from '../../../../lib/rowClick';

import styles from './styles.module.css';

// Per-type glyph + wash for the file-type tiles (Figma 3875:17651).
const FILE_TYPE_ICONS = {
	css: {
		icon: <CssLogoIcon size={ 18 } />,
		boxClass: styles.iconAccent,
	},
	js: {
		icon: <JavascriptLogoIcon size={ 18 } />,
		boxClass: styles.iconCaution,
	},
	fonts: {
		icon: <AdobeFontsLogoIcon size={ 18 } />,
		boxClass: styles.iconNeutral,
	},
	images: {
		icon: <ImageIcon size={ 18 } strokeWidth={ 4 / 3 } />,
		boxClass: styles.iconAccent,
	},
	documents: {
		icon: <FileTextIcon size={ 18 } />,
		boxClass: styles.iconAccent,
	},
};

const SelectField = ( {
	label,
	value,
	options,
	disabled,
	placeholder,
	onChange,
} ) => {
	// A stored value outside the presets keeps an option of its own so it stays
	// visible; an absent one (nothing read yet) falls through to the placeholder
	// instead of being rendered as a made-up choice.
	const opts =
		undefined === value ||
		options.some( ( option ) => option.value === value )
			? options
			: [ { value, label: String( value ) }, ...options ];

	return (
		<div className={ styles.field }>
			<TruncatedLabel
				bare
				className={ styles.fieldLabel }
				text={ label }
			/>
			<Select
				options={ opts }
				value={ value }
				placeholder={ placeholder }
				size="lg"
				disabled={ disabled }
				onChange={ onChange }
			/>
		</div>
	);
};

const CdnSettingsForm = () => {
	const {
		form,
		setChoice,
		toggleAutoSync,
		toggleFileType,
		toggleFolder,
		ready,
		placeholder,
	} = useCdnSettings();

	const autoDisabled = ! form.autoSyncEnabled;
	// Until the config lands there is no value to show, only DEFAULT_FORM's shape:
	// the selects fall back to the placeholder and every boolean control to its
	// neutral state, so a read that failed can never read as a chosen setting.
	const shown = ( value ) => ( ready ? value : undefined );

	return (
		<>
			<DisabledFieldset disabled={ ! ready }>
				<PageCard
					contentClassName={ styles.fieldsRow }
					title={ __( 'Automatic synchronization' ) }
					subtitle={ __(
						'Automatically synchronize changed files with the CDN'
					) }
					actionsClassName={ styles.autoToggle }
					headClassName={ styles.header }
					actions={
						<InfoToggle
							active={ form.autoSyncEnabled }
							unknown={ ! ready }
							onToggle={ toggleAutoSync }
							label={ __(
								'Automatically upload new and modified files'
							) }
							toggleLabel={ __(
								'Automatically upload new and modified files'
							) }
							tooltip={ __(
								'Uploads changed files on a schedule and retries the ones that failed'
							) }
						/>
					}
				>
					<SelectField
						label={ __( 'Auto upload interval' ) }
						options={ INTERVAL_OPTIONS }
						value={ shown( form.autoUploadInterval ) }
						placeholder={ placeholder }
						disabled={ autoDisabled }
						onChange={ setChoice( 'autoUploadInterval' ) }
					/>
					<SelectField
						label={ __( 'Full resync interval' ) }
						options={ RETRANSFER_INTERVAL_OPTIONS }
						value={ shown( form.retransferCycleInterval ) }
						placeholder={ placeholder }
						disabled={ autoDisabled }
						onChange={ setChoice( 'retransferCycleInterval' ) }
					/>
					<SelectField
						label={ __( 'Files per full resync' ) }
						options={ LIMIT_OPTIONS }
						value={ shown( form.retransferCycleLimit ) }
						placeholder={ placeholder }
						disabled={ autoDisabled }
						onChange={ setChoice( 'retransferCycleLimit' ) }
					/>
				</PageCard>

				<PageCard
					contentClassName={ styles.typesRow }
					title={ __( 'File types' ) }
					subtitle={ __(
						'Select the types of assets to synchronize with the CDN'
					) }
				>
					{ FILE_TYPE_OPTIONS.map( ( option ) => {
						const glyph = FILE_TYPE_ICONS[ option.key ];
						const checked = !! form.fileTypes[ option.key ];
						return (
							<label
								key={ option.key }
								htmlFor={ `tm-cdn-filetype-${ option.key }` }
								className={ styles.typeTile }
							>
								<span className={ styles.typeLead }>
									{ /* Indeterminate until the config is
									     read: five categories must not
									     render as confirmed (the checkbox
									     form of Toggle's `unknown`). */ }
									<Checkbox
										inTile
										id={ `tm-cdn-filetype-${ option.key }` }
										indeterminate={ ! ready }
										checked={ ready && checked }
										color={ token( 'bg-accent' ) }
										onChange={ () =>
											toggleFileType( option.key )
										}
									/>
									<TruncatedLabel
										bare
										className={ styles.typeLabel }
										text={ option.label }
									/>
								</span>
								<span
									className={ `${ styles.typeIcon } ${ glyph.boxClass }` }
								>
									{ glyph.icon }
								</span>
							</label>
						);
					} ) }
				</PageCard>

				<PageCard
					contentClassName={ styles.foldersRow }
					title={ __( 'Folder scope' ) }
					subtitle={ __(
						'Choose which folders are included in synchronization'
					) }
				>
					{ FOLDER_SCOPE_OPTIONS.map( ( option ) => (
						<div
							key={ option.key }
							className={ styles.folderSwitch }
							{ ...clickableRowProps(
								ready
									? () => toggleFolder( option.key )
									: undefined
							) }
						>
							<PageToggle
								surface
								className={ styles.folderTile }
								titleClassName={ styles.folderTitle }
								subtitleClassName={ styles.folderSubtitle }
								title={ option.title }
								subtitle={ option.description }
								active={
									!! form.folderScope[ option.key ] && ready
								}
							>
								<Toggle
									active={ !! form.folderScope[ option.key ] }
									unknown={ ! ready }
									onClick={ () => toggleFolder( option.key ) }
									label={ option.title }
								/>
							</PageToggle>
						</div>
					) ) }
				</PageCard>
			</DisabledFieldset>

			<UnsavedChangesBar />
		</>
	);
};

/**
 * CDN → Settings: the sync cadence, file types and folder scope, one draft
 * saved or discarded through the "Unsaved changes" bar pinned to the bottom of
 * the screen while it holds an edit, as on Tools → Settings. Leaving the tab
 * drops the draft.
 */
const CdnSettings = () => (
	<UnsavedChangesProvider>
		<CdnSettingsForm />
	</UnsavedChangesProvider>
);

export default CdnSettings;
