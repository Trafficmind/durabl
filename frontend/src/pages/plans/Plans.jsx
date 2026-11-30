import { PageHeader } from 'components/PageHeader';
import { PageContainer } from 'components/PageContainer';
import { PageErrorBanner } from 'components/PageErrorBanner';
import { SegmentedTabs } from 'components/SegmentedTabs';
import { __ } from 'lib/i18n';
import { PlanCatalog } from './catalog';
import { Checkout } from './checkout';
import { PlanReceipt } from './receipt';
import { LicenseKeyDialog } from './components/LicenseKeyDialog';
import { usePlans } from './hooks/usePlans';
import styles from './plans.module.css';

/**
 * Plans (the design's "Plans" boards): the plan list with its comparison, the
 * checkout of a connected account — payment with add-ons and the order
 * summary — and the receipt; "Have a license key?" opens the licence key
 * dialog. The plan list has the page header, its right side the
 * Yearly/Monthly switch in place of the account block (Figma 12056:345758);
 * a purchase's checkout has its own ("Upgrade to …", `Checkout`), and a change
 * and the receipt title themselves in their own cards. Managed
 * Services are not offered yet. A site without a connected account signs up in
 * the checkout's first steps, by an emailed code. Every paywall in the plugin
 * leads here.
 */
export const Plans = () => {
	const plans = usePlans();

	return (
		<PageContainer direction="column">
			{ plans.onPlans && (
				<PageHeader
					title={ plans.title }
					subtitle={
						<>
							{ plans.subtitle }
							<span className={ styles.dot } aria-hidden="true">
								·
							</span>
							<button
								type="button"
								className={ styles.licenseLink }
								onClick={ plans.openLicense }
							>
								{ __( 'Have a license key?' ) }
							</button>
						</>
					}
					showPeriod={ false }
					showAccount={ false }
					className={ styles.header }
					actions={
						plans.intervalTabs.length > 0 && (
							<SegmentedTabs
								tabs={ plans.intervalTabs }
								activeKey={ plans.interval }
								onSelect={ plans.setInterval }
								label={ __( 'Billing interval' ) }
								page
								inset
								fit
							/>
						)
					}
				/>
			) }
			<PageErrorBanner />
			{ plans.onPlans && (
				<PlanCatalog
					interval={ plans.interval }
					onSelect={ plans.startCheckout }
				/>
			) }
			{ plans.inCheckout && (
				<Checkout
					stage={ plans.stage }
					cart={ plans.cart }
					replace={ plans.replacing }
					onCartChange={ plans.setCart }
					interval={ plans.interval }
					connected={ plans.connected }
					accountEmail={ plans.accountEmail }
					onBack={ plans.backToPlans }
					onDone={ plans.finish }
				/>
			) }
			{ plans.done && <PlanReceipt receipt={ plans.receipt } /> }
			<LicenseKeyDialog
				open={ plans.licenseOpen }
				onClose={ plans.closeLicense }
			/>
		</PageContainer>
	);
};
