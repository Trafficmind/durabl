import { useLandingHighlight } from 'hooks/useLandingHighlight';
import { SUBSCRIPTION_CARD_ID } from '../../components/SubscriptionCard';
import { DOMAIN_CARD_ID } from '../../components/DomainCard';

/**
 * General's own behaviour: the activation banner's "Activate protection →"
 * brings the Subscription card into view, moves focus to it and highlights it
 * the way a link landing on a section does (`hooks/useLandingHighlight`), since
 * choosing a plan there is how protection is activated.
 *
 * "Finish domain setup" brings the Domain card into view the same way, since
 * it names what the linked domain still lacks.
 *
 * @return {{focusSubscription: Function, focusDomain: Function, subscriptionLanded: boolean}}
 *   the banner's handlers, and whether the Subscription card shows the
 *   highlight now
 */
export const useSettingsGeneral = () => {
	const { landed, highlight } = useLandingHighlight();

	return {
		focusSubscription: () => {
			const card = document.getElementById( SUBSCRIPTION_CARD_ID );
			if ( ! card ) {
				return;
			}
			card.scrollIntoView( { behavior: 'smooth', block: 'start' } );
			card.focus( { preventScroll: true } );
			highlight();
		},
		focusDomain: () => {
			const card = document.getElementById( DOMAIN_CARD_ID );
			if ( ! card ) {
				return;
			}
			card.scrollIntoView( { behavior: 'smooth', block: 'start' } );
			card.focus( { preventScroll: true } );
		},
		subscriptionLanded: landed,
	};
};
