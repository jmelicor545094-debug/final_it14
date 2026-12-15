const {readFileSync} = require('node:fs');
const {execute} = require('./ribbon-dom.cjs');
const pages=JSON.parse(readFileSync(process.argv[2],'utf8'));
const duplicates=[],empty_groups=[],before=[],body_matches=[];
for (const page of pages) {
    const current=page.panels.find(p=>p.current);
    const moduleLinks=current.groups.flat();
    for (const link of [...page.output,...page.actions]) {
        if (link.attributes.href && moduleLinks.some(m=>m.attributes.href===link.attributes.href)) before.push({role:page.role,page:page.url,label:link.text,href:link.attributes.href});
    }
    for (const link of page.body) if (moduleLinks.some(m=>m.attributes.href===link.attributes.href)) body_matches.push({role:page.role,page:page.url,label:link.text,href:link.attributes.href});
    const {panels}=execute(page);
    for (const panel of panels) {
        const hrefs=new Set(),labels=new Set();
        for (const link of panel.querySelectorAll('a[href]')) {
            const label=link.textContent.trim().replace(/\s+/g,' ');
            const href=link.getAttribute('href');
            if (hrefs.has(href) || labels.has(label)) duplicates.push({role:page.role,page:page.url,panel:panel.name,label,href});
            hrefs.add(href); labels.add(label);
        }
        for (const group of panel.children) if (!group.querySelectorAll('a,button,form').length) empty_groups.push({role:page.role,page:page.url,panel:panel.name});
    }
}
process.stdout.write(JSON.stringify({pages:pages.length,duplicates,empty_groups,before,body_matches}));
