import { Settings } from './Settings';
import { mountApp } from 'lib/mountApp';
import '../../global.css';
import 'assets/reset.css';
import 'assets/tokens.css';

mountApp( <Settings />, { rootId: 'durabl-settings-root' } );
