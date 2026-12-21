const { chromium } = require('playwright');
const fs = require('node:fs/promises');
const path = require('node:path');

async function main() {
  const pageUrl = process.argv[2];
  const outputDir = process.argv[3];
  if (!pageUrl || !outputDir) throw new Error('Uso: node src/download-season.js <pagina-da-temporada> <diretorio-de-saida>');
  const parsed = new URL(pageUrl);
  if (!['http:', 'https:'].includes(parsed.protocol)) throw new Error('URL HTTP/HTTPS obrigatória.');
  await fs.mkdir(outputDir, { recursive: true });

  const browser = await chromium.launch({
    headless: true,
    executablePath: process.env.CHROME_BIN || '/usr/bin/google-chrome',
    args: ['--no-sandbox']
  });
  try {
    const context = await browser.newContext({ acceptDownloads: true });
    const page = await context.newPage();
    const response = await page.goto(parsed.href, { waitUntil: 'domcontentloaded', timeout: 60000 });
    const status = response ? response.status() : null;
    if (status === 429 || status === 503) {
      const retryAfter = response.headers()['retry-after'] || null;
      console.error(JSON.stringify({ status, retryAfter, page: parsed.href }));
      process.exitCode = 3;
      return;
    }
    if (status === 404) {
      console.log(JSON.stringify({ status: 'season_not_found', page: parsed.href }));
      process.exitCode = 4;
      return;
    }
    if (status !== null && status >= 400) {
      throw new Error('Servidor respondeu HTTP ' + status + '; fila interrompida sem nova tentativa.');
    }

    const downloadLink = page.locator('a[href*="download-"]').first();
    try {
      await downloadLink.waitFor({ state: 'visible', timeout: 12000 });
    } catch {
      console.log(JSON.stringify({ status: 'no_english_package', page: parsed.href }));
      process.exitCode = 4;
      return;
    }
    const href = await downloadLink.getAttribute('href');
    console.log('Acionando download pelo navegador:', href);
    const [download] = await Promise.all([
      page.waitForEvent('download', { timeout: 60000 }),
      downloadLink.click({ noWaitAfter: true })
    ]);
    const failure = await download.failure();
    if (failure) throw new Error('Download falhou: ' + failure);
    const suggested = download.suggestedFilename();
    if (!/\.(zip|srt|rar|7z)$/i.test(suggested)) throw new Error('Formato inesperado: ' + suggested);
    const destination = path.join(outputDir, path.basename(suggested));
    await download.saveAs(destination);
    console.log(JSON.stringify({ page: page.url(), file: destination, suggestedFilename: suggested, status }));
  } finally {
    await browser.close();
  }
}
main().catch(error => { console.error(error.message); process.exitCode = 1; });
