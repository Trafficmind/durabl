import googleIcon from 'assets/brand/Google.svg';
import openAiIcon from 'assets/brand/OpenAI.svg';
import microsoftIcon from 'assets/brand/Microsoft.svg';
import metaIcon from 'assets/brand/Meta.svg';
import duckDuckGoIcon from 'assets/brand/Duck.svg';
import globeIcon from 'assets/icons/globe.svg';
import { makeIconResolver } from './iconResolver';

// Lowercase AI-crawler company/operator name → brand icon URL. Anything without
// a brand icon (Anthropic, Amazon, Apple, …) falls back to the globe.
const OPERATOR_ICONS = {
	google: googleIcon,
	openai: openAiIcon,
	microsoft: microsoftIcon,
	meta: metaIcon,
	duckduckgo: duckDuckGoIcon,
};

/**
 * Resolve an AI-crawler operator/company name (case-insensitive) to its brand
 * icon URL, falling back to the globe.
 */
export const getOperatorIconUrl = makeIconResolver( OPERATOR_ICONS, globeIcon );
