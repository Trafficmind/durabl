import { Plans } from './Plans';
import { mountApp } from 'lib/mountApp';
import '../../global.css';
import 'assets/reset.css';
import 'assets/tokens.css';

mountApp( <Plans />, { rootId: 'durabl-plans-root' } );
