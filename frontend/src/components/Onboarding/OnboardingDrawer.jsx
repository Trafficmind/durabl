import classNames from 'classnames';
import { __, sprintf } from 'lib/i18n';

import {
	CheckmarkIcon,
	ChevronRightIcon,
	FileSearchIcon,
	GlobeIcon,
	ShieldIcon,
	UserRoundIcon,
	XIcon,
} from 'assets/icons';
import { Button } from 'components/Button';
import { Drawer } from 'components/Drawer';
import { IconButton } from 'components/IconButton';
import { NoData } from 'components/NoData';
import { ProgressBar } from 'components/ProgressBar';
import { useOnboardingDrawer } from './hooks/useOnboardingDrawer';
import { AdditionalKeys } from './onboardingSteps';

import styles from './drawer.module.css';

const ADDITIONAL_ICONS = {
	[ AdditionalKeys.CONNECT ]: UserRoundIcon,
	[ AdditionalKeys.RECONNECT ]: UserRoundIcon,
	[ AdditionalKeys.EDGE ]: ShieldIcon,
	[ AdditionalKeys.CDN ]: GlobeIcon,
	[ AdditionalKeys.FILE_SECURITY ]: FileSearchIcon,
};

const StepRow = ( { row, onFollow } ) => (
	<div className={ styles.row }>
		<span className={ styles.rowMain }>
			<span className={ styles.status } aria-hidden="true">
				{ row.done ? (
					<span className={ styles.statusDone }>
						<CheckmarkIcon size={ 12 } />
					</span>
				) : (
					<span className={ styles.statusPending } />
				) }
			</span>
			<span className={ styles.rowText }>
				<a
					className={ styles.rowLink }
					href={ row.href ?? undefined }
					onClick={ onFollow }
				>
					{ row.title }
				</a>
				<span className={ styles.rowDesc }>{ row.description }</span>
			</span>
		</span>
		{ row.action ? (
			<Button
				variant="secondary"
				className={ styles.rowAction }
				loading={ row.busy }
				disabled={ row.disabled }
				onClick={ row.onAction }
			>
				{ row.buttonLabel }
			</Button>
		) : (
			<ChevronRightIcon
				size={ 20 }
				className={ styles.chevron }
				aria-hidden="true"
			/>
		) }
	</div>
);

const AdditionalRow = ( { row, onFollow } ) => {
	const Icon = ADDITIONAL_ICONS[ row.key ];
	return (
		<div className={ styles.row }>
			<span className={ styles.rowMainCentered }>
				<span className={ styles.tileAccent } aria-hidden="true">
					<Icon size={ 20 } />
				</span>
				<span className={ styles.rowText }>
					<a
						className={ styles.rowLink }
						href={ row.href ?? undefined }
						onClick={ onFollow }
					>
						{ row.title }
					</a>
					<span className={ styles.rowDesc }>
						{ row.description }
					</span>
				</span>
			</span>
			<ChevronRightIcon
				size={ 20 }
				className={ styles.chevron }
				aria-hidden="true"
			/>
		</div>
	);
};

/**
 * The setup drawer (design "Set up Durabl", TM-3472).
 *
 * @param {Object}   props
 * @param {boolean}  props.open    Whether the drawer is shown.
 * @param {Function} props.onClose Closes it (close button, Esc, outside click).
 */
export const OnboardingDrawer = ( { open, onClose } ) => {
	const {
		isLoading,
		isError,
		progress,
		groups,
		canApplyAll,
		applyingAll,
		applyAllDisabled,
		handleApplyAll,
		additional,
		closeOnFollow,
	} = useOnboardingDrawer( { onClose } );

	return (
		<Drawer
			open={ open }
			onClose={ onClose }
			label={ __( 'Set up Durabl' ) }
			minWidth={ 520 }
			maxWidth={ 520 }
			className={ styles.panel }
			scrim
		>
			<header className={ styles.header }>
				<div className={ styles.headerMain }>
					<div className={ styles.heading }>
						<h2 className={ styles.title }>
							{ __( 'Set up Durabl' ) }
						</h2>
						<p className={ styles.subtitle }>
							{ __(
								'Complete the essential setup steps and explore additional protection'
							) }
						</p>
					</div>
					<div className={ styles.progress }>
						<span className={ styles.progressText }>
							{ sprintf(
								/* translators: 1: steps done, 2: steps in total */
								__( '%1$d of %2$d done' ),
								progress.done,
								progress.total
							) }
						</span>
						<ProgressBar
							className={ styles.track }
							fillClassName={ styles.fill }
							value={ progress.done }
							max={ progress.total }
						/>
					</div>
				</div>
				<IconButton label={ __( 'Close' ) } onClick={ onClose }>
					<XIcon size={ 20 } className={ styles.closeIcon } />
				</IconButton>
			</header>

			{ isLoading || isError ? (
				<NoData
					label={ __( 'Loading…' ) }
					isLoading={ isLoading }
					unavailable={ isError }
				/>
			) : (
				<>
					{ groups.map( ( group, index ) => (
						<section key={ group.key } className={ styles.group }>
							<div className={ styles.groupHead }>
								<h3 className={ styles.groupTitle }>
									{ group.title }
								</h3>
								{ 0 === index && canApplyAll && (
									<Button
										loading={ applyingAll }
										disabled={ applyAllDisabled }
										onClick={ handleApplyAll }
									>
										{ __( 'Apply all' ) }
									</Button>
								) }
							</div>
							<div
								className={ classNames(
									styles.card,
									styles.list
								) }
							>
								{ group.rows.map( ( row ) => (
									<StepRow
										key={ row.key }
										row={ row }
										onFollow={ closeOnFollow }
									/>
								) ) }
							</div>
						</section>
					) ) }

					{ additional.length > 0 && (
						<section className={ styles.group }>
							<div className={ styles.groupHead }>
								<h3 className={ styles.groupTitle }>
									{ __( 'Additional protection' ) }
								</h3>
							</div>
							<div
								className={ classNames(
									styles.card,
									styles.list
								) }
							>
								{ additional.map( ( row ) => (
									<AdditionalRow
										key={ row.key }
										row={ row }
										onFollow={ closeOnFollow }
									/>
								) ) }
							</div>
						</section>
					) }
				</>
			) }
		</Drawer>
	);
};
