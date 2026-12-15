// Small DOM model for executing the real ribbon command builder without a build step.
const {readFileSync} = require('node:fs');
const {runInNewContext} = require('node:vm');
class Element {
    constructor(tag='div', text='', attributes={}) { this.tagName=tag.toUpperCase(); this._text=text; this.attributes={...attributes}; this.children=[]; this.parentElement=null; }
    get textContent() { return this._text + this.children.map(c=>c.textContent).join(''); }
    set textContent(value) { this._text=value; }
    get href() { return this.attributes.href; }
    set href(value) { this.attributes.href=value; }
    getAttribute(name) { return this.attributes[name] ?? null; }
    setAttribute(name,value) { this.attributes[name]=value; }
    hasAttribute(name) { return Object.hasOwn(this.attributes,name); }
    matches(selector) { return selector === 'a[href]' ? this.tagName==='A' && this.hasAttribute('href') : selector === '[data-print]' && this.hasAttribute('data-print'); }
    append(...nodes) { for (const node of nodes) { node.remove(); this.children.push(node); node.parentElement=this; } }
    prepend(node) { node.remove(); this.children.unshift(node); node.parentElement=this; }
    remove() { if (this.parentElement) this.parentElement.children=this.parentElement.children.filter(c=>c!==this); this.parentElement=null; }
    querySelectorAll(selector) { const all=this.children.flatMap(c=>[c,...c.querySelectorAll('*')]); if (selector==='*') return all; if (selector==='a[href]') return all.filter(c=>c.matches(selector)); if (selector==='.ribbon-group') return all.filter(c=>c.className==='ribbon-group'); if (selector==='a,button,form') return all.filter(c=>['A','BUTTON','FORM'].includes(c.tagName)); throw Error('Unexpected selector '+selector); }
}
const control = data => new Element(data.tag,data.text,data.attributes);
function execute(page) {
    const panels=page.panels.map(spec=>{ const panel=new Element(); panel.name=spec.name; for (const links of spec.groups) { const group=new Element(); group.className='ribbon-group'; group.append(...links.map(control)); panel.append(group); } return panel; });
    const current=panels[page.panels.findIndex(p=>p.current)];
    const document={baseURI:'http://localhost/',createElement:tag=>new Element(tag),createElementNS:(_,tag)=>new Element(tag)};
    const source=readFileSync('public/office-shell.js','utf8');
    const marker=source.indexOf('    // Ribbon destination identity');
    const start=marker === -1 ? source.indexOf('    function addCommands(') : marker;
    const end=source.indexOf('    const output =',start);
    const context={document,current,panels,URL,console:{warn(){}}};
    const vm=runInNewContext(source.slice(start,end)+'\n({addCommands});',context);
    vm.addCommands('Output',page.output.map(data=>[control(data),data.attributes['data-print']!==undefined?'print':'out']));
    vm.addCommands('Page actions',page.actions.map(data=>[control(data),'list']));
    return {panels,current};
}
module.exports={Element,execute};
