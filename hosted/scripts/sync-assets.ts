/** Copies the plugin's widget into public/assets, so the hosted service serves the same widget. */
import { copyFileSync } from 'node:fs';

for (const file of ['widget.js', 'mic-worklet.js']) {
	copyFileSync(new URL(`../../assets/${file}`, import.meta.url), new URL(`../public/assets/${file}`, import.meta.url));
}
console.log('Copied widget.js and mic-worklet.js.');
