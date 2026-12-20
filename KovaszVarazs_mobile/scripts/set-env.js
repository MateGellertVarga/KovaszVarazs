// A .env-ből (git-ignorált) legenerálja a src/environments/app-env.ts-t (szintén git-ignorált),
// hogy a titkos / nem publikus értékek ne kerüljenek a repóba.
// Automatikusan fut: npm start / npm run build / npm run watch előtt.
const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..');
const envFile = path.join(root, '.env');
const outFile = path.join(root, 'src', 'environments', 'app-env.ts');

const env = {};
if (fs.existsSync(envFile)) {
  for (const line of fs.readFileSync(envFile, 'utf8').split(/\r?\n/)) {
    const m = line.match(/^\s*([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)\s*$/);
    if (!m) continue;
    env[m[1]] = m[2].replace(/^(['"])(.*)\1$/, '$2');
  }
} else {
  console.warn('[set-env] Nincs .env fájl – üres értékekkel generálok (az önfrissítés ki lesz kapcsolva).');
}

const appEnv = {
  driveApkFileId: env.DRIVE_APK_FILE_ID || '',
};

const content =
  '// GENERÁLT FÁJL – ne szerkeszd és ne commitold! Forrás: .env, generátor: scripts/set-env.js\n' +
  `export const appEnv = ${JSON.stringify(appEnv, null, 2)};\n`;

fs.mkdirSync(path.dirname(outFile), { recursive: true });
if (!fs.existsSync(outFile) || fs.readFileSync(outFile, 'utf8') !== content) {
  fs.writeFileSync(outFile, content);
}
console.log('[set-env] src/environments/app-env.ts kész (önfrissítés: ' + (appEnv.driveApkFileId ? 'be' : 'ki') + ')');
