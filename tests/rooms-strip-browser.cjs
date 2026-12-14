'use strict';
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {chromium} = require('playwright');
const css = readFileSync(require('node:path').join(__dirname, '../plugin/assets/production-rooms.css'), 'utf8');
const labels = ['Standard', 'Premium', 'One Bedroom Suite', 'Thonglor Suite'];
async function main() {
    const browser = await chromium.launch({args:['--no-sandbox']});
    try {
        const page = await browser.newPage({viewport:{width:375,height:900}});
        await page.setContent('<style>body{margin:0}*{box-sizing:border-box} p{letter-spacing:2.2px}'+css+'</style>'+
            '<section class="sm-rooms-layout"><div class="sm-rooms-compact"><div class="sm-rooms-strip" tabindex="0">'+
            labels.map(s=>'<p class="sm-rooms-chip">'+s+'</p>').join('')+'</div></div></section>');
        const strip = page.locator('.sm-rooms-strip');
        const measured = () => strip.evaluate(s=>({range:s.scrollWidth-s.clientWidth, widths:[...s.children].map(x=>x.offsetWidth),
            overflow:document.documentElement.scrollWidth>innerWidth}));
        assert.deepEqual(await measured(), {range:138,widths:[85,86,155,123],overflow:false});
        await page.keyboard.press('Tab');
        assert.equal(await strip.evaluate(s=>s===document.activeElement&&s.matches(':focus-visible')),true);
        await page.keyboard.press('ArrowRight');
        await page.waitForFunction(()=>document.querySelector('.sm-rooms-strip').scrollLeft===40);
        await page.setViewportSize({width:768,height:900});
        assert.deepEqual(await measured(), {range:0,widths:[85,86,155,123],overflow:false});
        console.log('Rooms strip: 375px range 138 / keyboard 40; 768px range 0; no page overflow.');
    } finally { await browser.close(); }
}
main().catch(error=>{console.error(error);process.exitCode=1;});
