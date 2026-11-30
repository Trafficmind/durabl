import { useInstallationStatusQuery } from 'hooks/useInstallationStatusQuery';
import { blockConfirmation } from 'lib/crawlerCatalogue';

/**
 * Confirmation title/body for blocking reserved rows (Unknown Bots, Other Crawlers),
 * worded for the layer that will enforce it — shared by both blocking screens.
 * An unresolved status yields the text that makes no promise about scheduled tasks.
 *
 * @param {Array} [crawlers] rows being blocked.
 * @return {{title: string, body: string[]}} the translated confirmation.
 */
export const useCrawlerBlockConfirmation = ( crawlers = [] ) => {
	const { data } = useInstallationStatusQuery();

	return blockConfirmation( crawlers, {
		enforcedLocally: Boolean( data ) && ! data.domain_linked,
	} );
};
