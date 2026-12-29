import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { chromium } from 'playwright';

const root = process.env.WT_TEST_ROOT;
assert.ok(root && root.startsWith(process.env.RUNNER_TEMP + '/'));
const base = 'http://127.0.0.1:8793/webtrees';
const index = base + '/index.php';
const route = (name, params = {}) => index + '?' + new URLSearchParams({route: '/webtrees' + name, ...params});
const moduleName = '_potts_hero_slideshow_';
const admin = route('/module/' + moduleName + '/Admin');
const login = route('/login');
const tree = route('/tree/hero-fixture-a');
const browser = await chromium.launch({ headless: true });
const context = await browser.newContext();
const page = await context.newPage();
const logs = [];
page.on('pageerror', error => logs.push(error.message));
const screenshots = path.join(process.env.RUNNER_TEMP, 'hero-browser-results');
fs.mkdirSync(screenshots, {recursive: true});
const cli = (...args) => execFileSync('php', [path.join(root, 'index.php'), ...args], {cwd: root, stdio: 'inherit'});
function sql(script, ...args) {
  return execFileSync('python3', ['-c', script, path.join(root, 'data/hero_fixture.sqlite'), ...args], {encoding:'utf8'}).trim();
}
const fixtureImageScript = `
$dir=$argv[1];
foreach (['public.png'=>[48,140,70],'restricted.png'=>[180,40,40]] as $file=>$rgb) {
 $im=imagecreatetruecolor(640,400);
 imagefill($im,0,0,imagecolorallocate($im,...$rgb));
 imagepng($im,$dir.'/'.$file);
}
`;
const gedcom = `0 HEAD
1 SOUR HeroBrowserFixture
1 GEDC
2 VERS 5.5.1
2 FORM LINEAGE-LINKED
1 CHAR UTF-8
0 @I1@ INDI
1 NAME Synthetic /Example/
1 BIRT
2 DATE 1 JAN 1850
1 DEAT Y
0 @M1@ OBJE
1 FILE public.png
2 FORM png
2 TITL Synthetic public image
1 FILE restricted.png
2 FORM png
2 TITL Synthetic restricted image
2 RESN PRIVACY
0 TRLR
`;

async function visit(url) {
  const response = await page.goto(url, {waitUntil:'domcontentloaded'});
  assert.ok(response?.ok(), `Unexpected HTTP ${response?.status()} at ${url}`);
}
async function requireText(locator, expected) {
  await locator.waitFor({state:'visible', timeout:15000});
  assert.match(await locator.innerText(), expected);
}
async function selectObject() {
  const selector = page.locator('#hero-media-xref');
  // webtrees uses Tom Select's dropdown_input plugin for remote lookups.
  await page.locator('#hero-media-xref-ts-control').click();
  const input = page.locator('.ts-dropdown:visible input:visible');
  await input.waitFor({state:'visible',timeout:15000});
  await input.fill('M1');
  const option = page.locator('.ts-dropdown .option[data-value="M1"]');
  await option.waitFor({state:'visible',timeout:15000});
  await option.click();
  assert.equal(await selector.inputValue(), 'M1');
}
try {
  // Run the actual webtrees setup handler; all credentials/data are synthetic.
  const result = await context.request.post(index, {
    form:{step:'6',lang:'en-US',dbtype:'sqlite',dbname:'hero_fixture',tblpfx:'wt_',
      baseurl:base,wtname:'Hero Fixture Administrator',wtuser:'hero-fixture-admin',
      wtpass:'fixture-only-password-28',wtemail:'admin@example.invalid'},maxRedirects:0});
  assert.equal(result.status(),302, (await result.text()).slice(0,2500));
  assert.ok(fs.existsSync(path.join(root,'data/config.ini.php')));
  console.log('Official setup wizard created a fresh test database');

  cli('tree','hero-fixture-a','--create','--title=Hero Fixture A');
  cli('tree','hero-fixture-b','--create','--title=Hero Fixture B');
  // Set isolated media folders and a single homepage block. The real webtrees
  // CLI imports the GEDCOM and its indexed records; no service is substituted.
  const ids = JSON.parse(sql(`
import json, sqlite3, sys
with sqlite3.connect(sys.argv[1]) as db:
    rows = db.execute("SELECT gedcom_id,gedcom_name FROM wt_gedcom WHERE gedcom_name IN ('hero-fixture-a','hero-fixture-b')").fetchall()
    assert len(rows) == 2
    for ident,name in rows:
        db.execute("UPDATE wt_gedcom SET private=0,imported=1,media_folder=? WHERE gedcom_id=?",(name+'/',ident))
    db.execute("INSERT INTO wt_module (module_name,status) VALUES (?,?) ON CONFLICT(module_name) DO UPDATE SET status=excluded.status",(sys.argv[2],'enabled'))
    for ident,name in rows:
        db.execute("INSERT INTO wt_block (gedcom_id,location,block_order,module_name) VALUES (?,?,?,?)",(ident,'main',1,sys.argv[2]))
    print(json.dumps(dict((name,ident) for ident,name in rows)))
`,moduleName));
  const fixture = path.join(process.env.RUNNER_TEMP,'hero-fixture.ged');
  fs.writeFileSync(fixture,gedcom);
  const mediaDirectory=path.join(root,'data/hero-fixture-a');
  fs.mkdirSync(mediaDirectory,{recursive:true});
  execFileSync('php',['-r',fixtureImageScript,mediaDirectory]);
  cli('tree-import','hero-fixture-a',fixture);
  const originalImage = fs.readFileSync(path.join(mediaDirectory,'public.png'));
  const originalPrivateImage = fs.readFileSync(path.join(mediaDirectory,'restricted.png'));

  await visit(admin + '&tree_id=' + ids['hero-fixture-a']);
  if (!(await page.locator('#hero-media-xref').count())) {
    await visit(login);
    await page.locator('input[name=username]').fill('hero-fixture-admin');
    await page.locator('input[name=password]').fill('fixture-only-password-28');
    await page.locator('form').filter({has:page.locator('input[name=password]')}).locator('button[type=submit]').first().click();
    await visit(admin + '&tree_id=' + ids['hero-fixture-a']);
  }
  const expectedVersion = JSON.parse(fs.readFileSync(new URL('../../metadata.json', import.meta.url), 'utf8')).version;
  assert.equal((await page.locator('.potts-hero-version').innerText()).trim(), 'v' + expectedVersion, 'Displayed version must match the release metadata');
  const timing = page.locator('#potts-hero-transition-speed');
  assert.equal(await timing.inputValue(),'1150');
  assert.equal(await timing.evaluate(input=>input.validity.valid),true,'Default transition speed must pass native form validation');
  await page.locator('#potts-hero-interval').fill('7250');
  await timing.fill('1175');
  await Promise.all([
    page.waitForURL(url=>url.searchParams.get('saved')==='1',{timeout:15000}),
    page.getByRole('button',{name:'Save settings',exact:true}).click(),
  ]);
  assert.equal(await page.locator('#potts-hero-interval').inputValue(),'7250');
  assert.equal(await timing.inputValue(),'1175');
  await selectObject();
  const add = page.getByRole('button',{name:'Add existing image',exact:true});
  await add.click();
  const files = page.locator('#hero-media-file');
  await files.waitFor({state:'visible'});
  const options = await files.locator('option').allTextContents();
  assert.ok(options.some(text=>text.includes('public.png')),options.join('|'));
  assert.ok(options.some(text=>text.includes('restricted.png')),options.join('|'));
  await page.screenshot({path:path.join(screenshots,'file-choice.png'),fullPage:true});
  const chosen = await files.locator('option').filter({hasText:'public.png'}).getAttribute('value');
  await files.selectOption(chosen);
  await add.click();
  await requireText(page.locator('.potts-hero-notice').first(),/Existing media image added/);
  assert.equal(await page.locator('.potts-hero-slide-row').count(),1);
  const publicURL = await page.locator('.potts-hero-slide-row img').first().getAttribute('src');
  assert.match(publicURL,/media-[a-f0-9]{32}/);
  // Add the restricted FILE too, so guests must see only the public one.
  await selectObject();
  await add.click();
  await files.waitFor({state:'visible'});
  const restricted = await files.locator('option').filter({hasText:'restricted.png'}).getAttribute('value');
  await files.selectOption(restricted);
  await add.click();
  await requireText(page.locator('.potts-hero-notice').first(),/Existing media image added/);
  assert.equal(await page.locator('.potts-hero-slide-row').count(),2);
  const restrictedURL = await page.locator('.potts-hero-slide-row').filter({hasText:'restricted.png'}).locator('img').getAttribute('src');
  const privateResult = await context.request.get(restrictedURL);
  assert.equal(privateResult.status(),200);
  assert.match(privateResult.headers()['content-type'],/^image\//);

  const guest = await browser.newContext();
  const guestPage = await guest.newPage();
  const homepage = await guestPage.goto(tree,{waitUntil:'domcontentloaded'});
  assert.ok(homepage?.ok());
  const images = guestPage.locator('.ourfamily-hero img');
  await images.first().waitFor({state:'visible'});
  assert.equal(await images.count(),1,'Restricted FILE leaked into public slideshow');
  assert.equal(await images.first().getAttribute('src'),publicURL);
  assert.equal(await images.first().evaluate(img=>img.complete && img.naturalWidth>0).catch(()=>false) || await images.first().evaluate(img=>img.decode().then(()=>true)),true);
  const guestImage = await guest.request.get(publicURL);
  assert.equal(guestImage.status(),200);
  assert.match(guestImage.headers()['content-type'],/^image\//);
  assert.match(guestImage.headers()['cache-control'],/private.*no-store/);
  assert.ok((await guestImage.body()).length>100);
  assert.equal((await guest.request.get(restrictedURL)).status(),404,'Direct private image URL must fail closed');
  const crossTree = new URL(publicURL);
  crossTree.searchParams.set('tree_id',ids['hero-fixture-b']);
  assert.equal((await guest.request.get(crossTree.href)).status(),404,'Cross-tree request must fail closed');
  await guestPage.screenshot({path:path.join(screenshots,'guest-homepage.png'),fullPage:true});

  console.log('Real browser verified private FILE exclusion, actual thumbnail and direct/cross-tree denial.');
  // Real admin removal, no deletion of the original webtrees media.
  page.once('dialog',dialog=>dialog.accept());
  await Promise.all([
    page.waitForURL(url=>url.searchParams.get('deleted')==='1',{timeout:15000}),
    page.locator('.potts-hero-slide-row').filter({hasText:'public.png'}).getByRole('button',{name:'Remove',exact:true}).click(),
  ]);
  await requireText(page.locator('.potts-hero-notice').first(),/The slide has been removed/);
  assert.equal(await page.locator('.potts-hero-slide-row').count(),1);
  assert.deepEqual(fs.readFileSync(path.join(mediaDirectory,'public.png')),originalImage);
  assert.deepEqual(fs.readFileSync(path.join(mediaDirectory,'restricted.png')),originalPrivateImage);
  assert.equal((await guest.request.get(publicURL)).status(),404);
  await guest.close();
  console.log('Native media search, exact FILE picker, actual thumbnail render, guest FILE privacy, cross-tree denial and non-destructive removal passed.');
} catch(error) {
  console.log('Current location:',page.url());
  console.log('Page body:',(await page.locator('body').innerText().catch(()=>'' )).slice(0,6000));
  console.log('Browser errors:',logs);
  await page.screenshot({path:path.join(screenshots,'failure.png'),fullPage:true}).catch(()=>{});
  throw error;
} finally {
  await browser.close();
}
