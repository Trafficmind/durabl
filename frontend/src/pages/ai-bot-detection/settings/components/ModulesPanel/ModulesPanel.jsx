import { __, sprintf } from 'lib/i18n';

import {
	CodeXmlIcon,
	FingerprintIcon,
	ModuleDatabaseIcon,
	ModuleGlobeIcon,
} from 'assets/icons';
import { Toggle } from 'components/Toggle';
import { Slider } from 'components/Slider';
import { IconTile } from 'components/IconTile';
import { useModulesPanel } from './hooks/useModulesPanel';
import { PageCard } from 'components/PageCard';
import { NoData } from 'components/NoData';
import { canManageNetwork } from 'lib/networkScope';
import { TruncatedLabel } from 'components/TruncatedLabel';

import s from './styles.module.css';

const WEIGHT_MIN = 1;
const WEIGHT_MAX = 10;

// Each module's tile glyph (Figma); a module this build does not know gets the
// generic code glyph.
const MODULE_ICON = {
	ja4: FingerprintIcon,
	coraza: CodeXmlIcon,
	ip_blacklist: ModuleGlobeIcon,
	asn_blacklist: ModuleDatabaseIcon,
	jsf: CodeXmlIcon,
};

// The WAF page lives in the network admin; a subsite admin has no URL for it.
const WAF_URL = window.durabl?.adminUrls?.waf ?? '';

/**
 * The Modules card of the Settings tab (Figma): a bordered table of the
 * detection modules — icon and name, enable switch, weight slider with its
 * value, and the module's configuration link. Editing is disabled unless the
 * detection mode is "custom" — same rule as the Scoring Rule card. Edits are
 * saved automatically by the tab's form hook.
 * @param {Object}   root0
 * @param {Object}   root0.form
 * @param {Function} root0.setForm
 * @param {string}   [root0.placeholder]        stands in for the empty state while `! ready`
 * @param {Function} root0.onNavigateCategories
 * @param            root0.unavailable
 * @param {boolean}  [root0.keepControls]       with `unavailable`: no domain is linked yet,
 *                                              so the column headers stay over the empty state
 */
const ModulesPanel = ( {
	form,
	setForm,
	placeholder,
	onNavigateCategories,
	unavailable,
	keepControls = false,
} ) => {
	const { modules, isCustomMode, onModuleChange } = useModulesPanel( {
		form,
		setForm,
	} );

	/* An unread module set is an empty array too — so a failed read says
	   "Data unavailable" and one in flight shows the loading placeholder,
	   rather than either reading as "this zone runs no detection modules". */
	const emptyState = (
		<div className={ s.empty }>
			<NoData unavailable={ unavailable } label={ placeholder } />
		</div>
	);

	const hideHead = unavailable && 0 === modules.length && ! keepControls;

	return (
		<PageCard
			className={ s.panel }
			title={ __( 'Modules' ) }
			subtitle={ __(
				'Enable detection modules and configure signal weights'
			) }
			// The table sits 16px under the heading, no line between (Figma).
			divided={ false }
			contentClassName={ s.body }
		>
			<div className={ s.tableScroll }>
				<div className={ s.table }>
					{ ! hideHead && (
						<div className={ s.headRow }>
							<span className={ `${ s.cell } ${ s.colName }` }>
								{ __( 'Module' ) }
							</span>
							<span className={ `${ s.cell } ${ s.colEnabled }` }>
								{ __( 'Enabled' ) }
							</span>
							<span className={ `${ s.cell } ${ s.colWeight }` }>
								{ __( 'Weight' ) }
							</span>
							{ /* The weight's value has a column of its own. */ }
							<span className={ s.cell } />
							<span
								className={ `${ s.cell } ${ s.colSettings }` }
							>
								{ __( 'Configuration' ) }
							</span>
						</div>
					) }

					{ modules.map( ( module ) => {
						const Icon = MODULE_ICON[ module.code ] ?? CodeXmlIcon;

						return (
							<div className={ s.row } key={ module.code }>
								<span
									className={ `${ s.cell } ${ s.colName }` }
								>
									<IconTile size="sm">
										<Icon
											size={ 20 }
											strokeWidth={ 1.56 }
										/>
									</IconTile>
									<TruncatedLabel
										bare
										className={ s.name }
										text={ module.name }
									/>
								</span>

								<div
									className={ `${ s.cell } ${ s.colEnabled }` }
								>
									<Toggle
										active={ Boolean( module.enabled ) }
										disabled={ ! isCustomMode }
										onClick={ () =>
											onModuleChange( module.code, {
												enabled: ! module.enabled,
											} )
										}
										label={ sprintf(
											/* translators: %s: module name */
											__( 'Enable %s' ),
											module.name
										) }
									/>
								</div>

								<div
									className={ `${ s.cell } ${ s.colWeight }` }
								>
									<Slider
										min={ WEIGHT_MIN }
										max={ WEIGHT_MAX }
										step={ 1 }
										value={ module.weight }
										disabled={ ! isCustomMode }
										onChange={ ( weight ) =>
											onModuleChange( module.code, {
												weight,
											} )
										}
										ariaLabel={ sprintf(
											/* translators: %s: module name */
											__( 'Weight for %s' ),
											module.name
										) }
									/>
								</div>

								<div className={ s.cell }>
									<span
										className={ `${ s.weightValue } ${
											isCustomMode
												? s.weightValueActive
												: ''
										}` }
									>
										{ module.weight }
									</span>
								</div>

								<div
									className={ `${ s.cell } ${ s.colSettings }` }
								>
									{ module.code === 'coraza' && (
										<div className={ s.rulesGroup }>
											{ /* WAF_URL must be non-empty:
											     assigning '' to
											     window.location.href
											     reloads the current page
											     instead of navigating. */ }
											{ module.use_custom_rules &&
											canManageNetwork() &&
											'' !== WAF_URL ? (
												<button
													type="button"
													className={
														s.categoriesLink
													}
													onClick={ () => {
														window.location.href =
															WAF_URL;
													} }
												>
													{ __( 'Rules' ) }
												</button>
											) : (
												<span
													className={ s.rulesLabel }
												>
													{ __( 'Rules' ) }
												</span>
											) }
											<Toggle
												active={ Boolean(
													module.use_custom_rules
												) }
												disabled={ ! isCustomMode }
												onClick={ () =>
													onModuleChange(
														module.code,
														{
															use_custom_rules:
																! module.use_custom_rules,
														}
													)
												}
												label={ __(
													'Use custom rules'
												) }
											/>
										</div>
									) }
									{ ( module.code === 'ip_blacklist' ||
										module.code === 'asn_blacklist' ) && (
										<button
											type="button"
											className={ s.categoriesLink }
											onClick={ onNavigateCategories }
										>
											{ __( 'Categories' ) }
										</button>
									) }
									{ module.code !== 'coraza' &&
										module.code !== 'ip_blacklist' &&
										module.code !== 'asn_blacklist' && (
											<span className={ s.emptyDash }>
												—
											</span>
										) }
								</div>
							</div>
						);
					} ) }

					{ 0 === modules.length && emptyState }
				</div>
			</div>
		</PageCard>
	);
};

export default ModulesPanel;
