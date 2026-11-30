import { __ } from 'lib/i18n';
import { CopyIcon, DownloadIcon, MailIcon, SendIcon } from 'assets/icons';
import { Button } from 'components/Button';
import { Dropdown } from 'components/Dropdown';
import { NoData } from 'components/NoData';
import { PageCard } from 'components/PageCard';
import { boardStroke } from '../../lib/iconStroke';
import { ConstantsGrid } from '../components/ConstantsGrid';
import { FactRows } from '../components/FactRows';
import { FactStrip } from '../components/FactStrip';
import { InfoTable } from '../components/InfoTable';
import { OutboundTest } from '../components/OutboundTest';
import { StatusList } from '../components/StatusList';
import { SupportRequestDialog } from '../components/SupportRequestDialog';
import {
	CRON_COLUMNS,
	DROPIN_COLUMNS,
	EXTENSION_COLUMNS,
	HOOK_COLUMNS,
	PACKAGE_COLUMNS,
	TABLE_COLUMNS,
} from './columns';
import { useSiteInformation } from './hooks/useSiteInformation';
import styles from './styles.module.css';

// The report buttons' icons at 16px and the board's 1.3px line, each on the
// grid it is drawn on: Copy on 16 units, Download on Lucide's 24.
const copyIcon = (
	<CopyIcon
		size={ 16 }
		strokeWidth={ boardStroke( 16, 16 ) }
		aria-hidden="true"
	/>
);
const downloadIcon = (
	<DownloadIcon
		width={ 16 }
		height={ 16 }
		strokeWidth={ boardStroke( 16 ) }
		aria-hidden="true"
	/>
);
const mailIcon = (
	<MailIcon
		size={ 16 }
		strokeWidth={ boardStroke( 16 ) }
		aria-hidden="true"
	/>
);
const sendIcon = (
	<SendIcon
		size={ 16 }
		strokeWidth={ boardStroke( 16 ) }
		aria-hidden="true"
	/>
);

const LOADING = __( 'Loading…' );

// A check's "Check again" link, held while the check runs.
const checkAgain = ( checking, onClick ) => (
	<Button variant="link" disabled={ checking } onClick={ onClick }>
		{ __( 'Check again' ) }
	</Button>
);

// Below these widths a table scrolls inside its frame instead of squeezing
// its columns: the width each table has at the page's narrowest desktop
// layout, measured on the stand — a full-width card's table at 1100px, one in
// a half-width card at 1101px, the last width that still pairs the cards.
const FULL_TABLE = 864;
const HALF_TABLE = 406;

const byKey = ( row ) => row.key;
const byName = ( row ) => row.name;

/**
 * Tools → Site Information (Tools design, "Tools · Site information · Compact"
 * board): the Durabl card with the report actions, then one card per area —
 * paired two to a row where the board pairs them.
 *
 * @param {Object}   props
 * @param {Function} props.onOpenDatabase         opens the Database tab
 * @param {Function} props.onOpenClientIpSettings opens Settings at Client IP detection
 */
export const ToolsSiteInformation = ( {
	onOpenDatabase,
	onOpenClientIpSettings,
} ) => {
	const {
		ready,
		isLoading,
		unavailable,
		cards,
		copyLabel,
		handleCopy,
		reportActionsAllowed,
		handleDownloadPdf,
		emailing,
		handleEmailPdf,
		supportOpen,
		openSupport,
		closeSupport,
		reportBusy,
		timeChecking,
		recheckTime,
		connectivityChecking,
		recheckConnectivity,
		onPhpInfo,
		wafUrl,
		logColumns,
		connectionTargets,
	} = useSiteInformation( { onOpenDatabase, onOpenClientIpSettings } );

	if ( ! ready ) {
		return (
			<PageCard contentClassName={ styles.body } title={ __( 'Durabl' ) }>
				<NoData
					height={ 300 }
					label={ isLoading ? LOADING : undefined }
					isLoading={ isLoading }
					unavailable={ unavailable }
				/>
			</PageCard>
		);
	}

	const {
		durabl,
		server,
		time,
		database,
		wordpress,
		extensions,
		plugins,
		muPlugins,
		dropins,
		themes,
		logs,
		cron,
		clientIp,
		fileAccess,
		signinHooks,
		firewall,
		connectivity,
	} = cards;

	return (
		<div className={ styles.page }>
			<PageCard
				contentClassName={ styles.body }
				title={ durabl.title }
				subtitle={ durabl.subtitle }
				headClassName={ styles.headWrap }
				actionsClassName={ styles.actions }
				actions={
					<>
						<Button
							tone="neutral"
							look="outline"
							icon={ copyIcon }
							loading={ reportBusy }
							onClick={ handleCopy }
						>
							{ copyLabel }
						</Button>
						{ reportActionsAllowed && (
							<>
								<Dropdown
									fixedMenu
									disabled={ emailing }
									menuClassName={ styles.reportMenu }
									trigger={ ( open ) => (
										<Button
											tone="neutral"
											look="outline"
											icon={ downloadIcon }
											loading={ emailing }
											ariaExpanded={ open }
										>
											{ __( 'Download report' ) }
										</Button>
									) }
								>
									{ ( close ) => (
										<div
											role="menu"
											aria-label={ __(
												'Download report'
											) }
											className={ styles.menuItems }
										>
											<button
												type="button"
												role="menuitem"
												className={ styles.menuItem }
												onClick={ () => {
													close();
													handleDownloadPdf();
												} }
											>
												{ downloadIcon }
												{ __( 'Download PDF' ) }
											</button>
											<button
												type="button"
												role="menuitem"
												className={ styles.menuItem }
												onClick={ () => {
													close();
													handleEmailPdf();
												} }
											>
												{ mailIcon }
												{ __( 'Email PDF to me' ) }
											</button>
										</div>
									) }
								</Dropdown>
								<Button
									tone="accent"
									icon={ sendIcon }
									onClick={ openSupport }
								>
									{ __( 'Send to support' ) }
								</Button>
							</>
						) }
					</>
				}
			>
				<FactStrip facts={ durabl.facts } />
			</PageCard>

			<div className={ styles.pair }>
				<PageCard
					contentClassName={ styles.body }
					title={ server.title }
					subtitle={ server.subtitle }
					actions={
						onPhpInfo && (
							<Button variant="link" onClick={ onPhpInfo }>
								{ __( 'View phpinfo()' ) }
							</Button>
						)
					}
				>
					<FactRows rows={ server.rows } />
				</PageCard>
				<PageCard
					contentClassName={ styles.body }
					title={ time.title }
					subtitle={ time.subtitle }
					actions={ checkAgain( timeChecking, recheckTime ) }
				>
					<FactRows rows={ time.rows } />
				</PageCard>
			</div>

			<PageCard
				contentClassName={ styles.body }
				title={ database.title }
				subtitle={ database.subtitle }
				actions={
					<Button variant="link" onClick={ onOpenDatabase }>
						{ __( 'Open database' ) }
					</Button>
				}
			>
				<FactStrip facts={ database.facts } />
				<dl className={ styles.details }>
					{ database.details.map( ( item ) => (
						<div key={ item.key } className={ styles.detailItem }>
							<dt className={ styles.detailLabel }>
								{ item.label }
							</dt>
							<dd className={ styles.detailValue }>
								{ item.text }
							</dd>
						</div>
					) ) }
				</dl>
				<div className={ styles.rule } />
				<InfoTable
					ariaLabel={ __( 'Tables' ) }
					scrollMinWidth={ FULL_TABLE }
					columns={ TABLE_COLUMNS }
					rows={ database.table.rows }
					getRowKey={ byName }
					pageSize={ 10 }
				/>
			</PageCard>

			<PageCard
				contentClassName={ styles.body }
				title={ wordpress.title }
				subtitle={ wordpress.subtitle }
			>
				<FactStrip facts={ wordpress.facts } />
				<div className={ styles.rule } />
				<ConstantsGrid groups={ wordpress.groups } />
			</PageCard>

			<PageCard
				contentClassName={ styles.body }
				title={ extensions.title }
				subtitle={ extensions.subtitle }
			>
				<InfoTable
					ariaLabel={ extensions.title }
					scrollMinWidth={ FULL_TABLE }
					columns={ EXTENSION_COLUMNS }
					rows={ extensions.rows }
					getRowKey={ byKey }
				/>
			</PageCard>

			<div className={ styles.pair }>
				<PageCard
					contentClassName={ styles.body }
					title={ plugins.title }
					subtitle={ plugins.subtitle }
				>
					<InfoTable
						ariaLabel={ plugins.title }
						scrollMinWidth={ HALF_TABLE }
						columns={ PACKAGE_COLUMNS }
						rows={ plugins.rows }
						getRowKey={ byKey }
						pageSize={ 5 }
					/>
				</PageCard>
				<PageCard
					contentClassName={ styles.body }
					title={ muPlugins.title }
					subtitle={ muPlugins.subtitle }
				>
					<InfoTable
						ariaLabel={ muPlugins.title }
						scrollMinWidth={ HALF_TABLE }
						columns={ PACKAGE_COLUMNS }
						rows={ muPlugins.rows }
						getRowKey={ byKey }
						pageSize={ 5 }
					/>
				</PageCard>
			</div>

			<div className={ styles.pair }>
				<PageCard
					contentClassName={ styles.body }
					title={ dropins.title }
					subtitle={ dropins.subtitle }
				>
					<InfoTable
						ariaLabel={ dropins.title }
						scrollMinWidth={ HALF_TABLE }
						columns={ DROPIN_COLUMNS }
						rows={ dropins.rows }
						getRowKey={ byKey }
						pageSize={ 5 }
					/>
				</PageCard>
				<PageCard
					contentClassName={ styles.body }
					title={ themes.title }
					subtitle={ themes.subtitle }
				>
					<InfoTable
						ariaLabel={ themes.title }
						scrollMinWidth={ HALF_TABLE }
						columns={ PACKAGE_COLUMNS }
						rows={ themes.rows }
						getRowKey={ byKey }
						pageSize={ 5 }
					/>
				</PageCard>
			</div>

			<PageCard
				contentClassName={ styles.body }
				title={ logs.title }
				subtitle={ logs.subtitle }
			>
				<InfoTable
					ariaLabel={ __( 'Log files' ) }
					scrollMinWidth={ FULL_TABLE }
					columns={ logColumns }
					rows={ logs.rows }
					getRowKey={ byKey }
					emptyLabel={ __( 'No log files found' ) }
				/>
			</PageCard>

			<div className={ styles.pair }>
				<PageCard
					contentClassName={ styles.body }
					title={ cron.title }
					subtitle={ cron.subtitle }
				>
					<InfoTable
						ariaLabel={ __( 'Scheduled events' ) }
						scrollMinWidth={ HALF_TABLE }
						columns={ CRON_COLUMNS }
						rows={ cron.rows }
						getRowKey={ byKey }
						pageSize={ 10 }
					/>
				</PageCard>
				<div className={ styles.stack }>
					<PageCard
						contentClassName={ styles.body }
						title={ clientIp.title }
						subtitle={ clientIp.subtitle }
						className={ styles.fixed }
						actions={
							<Button
								variant="link"
								onClick={ onOpenClientIpSettings }
							>
								{ __( 'Client IP settings' ) }
							</Button>
						}
					>
						<FactRows rows={ clientIp.rows } />
					</PageCard>
					<PageCard
						contentClassName={ styles.body }
						title={ fileAccess.title }
						subtitle={ fileAccess.subtitle }
						className={ styles.grow }
					>
						<StatusList items={ fileAccess.items } />
					</PageCard>
				</div>
			</div>

			<PageCard
				contentClassName={ styles.body }
				title={ signinHooks.title }
				subtitle={ signinHooks.subtitle }
			>
				<InfoTable
					ariaLabel={ signinHooks.title }
					scrollMinWidth={ FULL_TABLE }
					columns={ HOOK_COLUMNS }
					rows={ signinHooks.rows }
					getRowKey={ byKey }
					pageSize={ 10 }
				/>
			</PageCard>

			<div className={ styles.pair }>
				<PageCard
					contentClassName={ styles.body }
					title={ firewall.title }
					subtitle={ firewall.subtitle }
					actions={
						wafUrl && (
							<Button variant="link" href={ wafUrl }>
								{ __( 'Open Web Firewall' ) }
							</Button>
						)
					}
				>
					<FactRows rows={ firewall.rows } />
				</PageCard>
				<PageCard
					contentClassName={ styles.body }
					title={ connectivity.title }
					subtitle={ connectivity.subtitle }
					actions={ checkAgain(
						connectivityChecking,
						recheckConnectivity
					) }
				>
					<StatusList items={ connectivity.checks } />
					<div className={ styles.rule } />
					<FactRows rows={ connectivity.rows } />
					<div className={ styles.rule } />
					<OutboundTest targets={ connectionTargets } />
				</PageCard>
			</div>
			{ supportOpen && <SupportRequestDialog onClose={ closeSupport } /> }
		</div>
	);
};
