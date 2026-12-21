const { chromium } = require('playwright');

async function main() {
  const target = process.argv[2];
  if (!target) {
    console.error('Uso: npm start -- <URL-do-provedor>');
    process.exitCode = 2;
    return;
  }
  const url = new URL(target);
  if (!['http:', 'https:'].includes(url.protocol)) {
    throw new Error('A URL precisa usar HTTP ou HTTPS.');
  }
  const browser = await chromium.launch({ headless: false });
  try {
    const page = await browser.newPage();
    await page.goto(url.href, { waitUntil: 'domcontentloaded' });
    console.log('Página aberta. Busca será implementada após escolhermos o provedor.');
    await page.pause();
  } finally {
    await browser.close();
  }
}
main().catch(error => { console.error(error.message); process.exitCode = 1; });
