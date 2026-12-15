/* SVG geometry uses server-provided series. CSS variables follow screen and print themes. */
(() => {
    const color = token => 'var(--' + token + ')';
    const teal=color('aqua'), blue=color('blue'), slate=color('slate'), muted=color('muted'), white=color('plot-on-hero');
    const palette=[teal,blue,slate,color('amber'),color('green'),muted];
    const risks=['red','amber','blue','green'].map(color);
    const compact=new Intl.NumberFormat('en-PH',{maximumFractionDigits:0});
    const fields=(rows,key)=>rows.map(row=>Number(row[key]));
    const series=(label,values,ink)=>({label,data:values,backgroundColor:ink,borderColor:ink});
    function mount(host, draw) {
        draw(host);
        if (window.ResizeObserver) new ResizeObserver(() => draw(host)).observe(host);
    }

    function svgPlot(host,id,type,labels,sets,highlighted = () => false) {
        const svg = document.createElementNS('http://www.w3.org/2000/svg','svg');
        const width = Math.max(180,host.clientWidth || 420), height = host.clientHeight || 150;
        svg.setAttribute('aria-hidden','true');
        svg.setAttribute('viewBox','0 0 '+width+' '+height);
        function shape(name,attrs,text) {
            const el = document.createElementNS(svg.namespaceURI,name);
            Object.entries(attrs).forEach(([k,v])=>el.setAttribute(k,v));
            if (text !== undefined) el.textContent = text;
            svg.append(el);
            return el;
        }
        const cx=width/2, cy=height/2;
        if (type==='doughnut' || type==='radar') {
            const values=sets[0].data;
            const radius=Math.min(cx,cy)*(type==='radar'?.70:.78);
            if(type==='doughnut') {
                const total=values.reduce((a,b)=>a+b,0); let offset=0;
                values.forEach((v,i)=>{
                    if (!v) return;
                    const share=100*v/total;
                    shape('circle',{cx,cy,r:radius,fill:'none',stroke:sets[0].backgroundColor[i],'stroke-width':radius*.36,pathLength:100,'stroke-dasharray':share+' '+(100-share),'stroke-dashoffset':-offset,transform:'rotate(-90 '+cx+' '+cy+')'});
                    offset+=share;
                });
            } else {
                const max=Math.max(100,...values);
                const point=(i,f)=>[cx+Math.sin(i*2*Math.PI/values.length)*radius*f,cy-Math.cos(i*2*Math.PI/values.length)*radius*f];
                for(const scale of [.25,.5,.75,1]) shape('polygon',{points:values.map((_,i)=>point(i,scale).join(',')).join(' '),fill:'none',stroke:color('index')});
                shape('polygon',{points:values.map((v,i)=>point(i,v/max).join(',')).join(' '),fill:teal,'fill-opacity':.22,stroke:teal});
                values.forEach((v,i)=>{const [x,y]=point(i,1.13);shape('circle',{cx:point(i,v/max)[0],cy:point(i,v/max)[1],r:3,fill:blue});shape('text',{x:Math.min(width-28,Math.max(28,x)),y,'font-size':10,fill:muted,'text-anchor':'middle'},labels[i].split(' ')[0]);});
            }
        } else {
            const ink=['purchases','history'].includes(id)?white:muted;
            const values=sets.flatMap(s=>s.data);
            const high=Math.max(1,...values), low=Math.min(0,...values);
            const base=height-24, step=(width-12)/labels.length;
            const y=v=>base-(base-20)*(v-low)/(high-low);
            const x=i=>6+(i+.5)*step;
            for(const level of [0,.5,1])shape('line',{x1:4,x2:width-4,y1:y(low+(high-low)*level),y2:y(low+(high-low)*level),stroke:ink,'stroke-opacity':.14});
            sets.forEach((s,n)=>{
                const points=s.data.map((v,i)=>[x(i),y(v)]);
                if(type==='line'){
                    shape('polygon',{points:[[x(0),base],...points,[x(labels.length-1),base]].map(p=>p.join(',')).join(' '),fill:s.borderColor,'fill-opacity':.13});
                    shape('polyline',{points:points.map(p=>p.join(',')).join(' '),fill:'none',stroke:s.borderColor,'stroke-width':2});
                    points.forEach(([px,py])=>shape('circle',{cx:px,cy:py,r:2,fill:s.borderColor}));
                }else{
                    const w=step*.66/sets.length;
                    points.forEach(([px,py],i)=>{
                        const shade=Array.isArray(s.backgroundColor)?s.backgroundColor[i]:s.backgroundColor;
                        shape('rect',{x:px-step*.33+n*w,y:Math.min(y(0),py),width:w*.92,height:Math.abs(y(0)-py),rx:3,fill:shade});
                        if(id==='monthly' && highlighted(i)) shape('text',{x:px,y:Math.max(10,py-4),'text-anchor':'middle',fill:ink,'font-size':10},compact.format(s.data[i]));
                    });
                }
            });
            if(id!=='history')labels.forEach((label,i)=>{
                shape('text',{x:x(i),y:height-5,'text-anchor':'middle',fill:ink,'font-size':Math.min(10,step*.47)},label.toUpperCase());
            });
        }

        host.querySelector('svg')?.remove();
        host.append(svg);
    }

document.querySelectorAll('[data-dashboard]').forEach(root => {
    const data = JSON.parse(root.dataset.dashboard);
    let mode = 'in';
    const monthEnd = data.year === data.currentYear ? data.month : data.year < data.currentYear ? 12 : 0;
    const highlighted = i => i < monthEnd && i >= monthEnd - 3;
    function spec(id) {
        const months = data.months.map(r => r.label);
        switch (id) {
        case 'monthly': return ['bar',months,[series(mode,fields(data.months,mode),months.map((_,i)=>highlighted(i)?teal:slate))]];
        case 'history': return ['line',data.history.map(r=>r.label),[series('PHP',fields(data.history,'value'),teal)]];
        case 'category': return ['doughnut',data.categories.map(r=>r.label),[series('PHP',fields(data.categories,'value'),data.categories.map((_,i)=>palette[i%palette.length]))]];
        case 'expiry': return ['doughnut',data.riskUnits.map(r=>r.label),[series('Units',fields(data.riskUnits,'count'),risks)]];
        case 'health': return ['radar',data.coverage.map(r=>r.label),[series('Coverage (%)',fields(data.coverage,'percent'),teal)]];
        case 'purchases': return ['bar',data.annualOrders.map(r=>r.label),[series('Ordered',fields(data.annualOrders,'ordered'),blue),series('Received',fields(data.annualOrders,'received'),teal)]];
        }
    }

    function draw(host) {
        svgPlot(host,host.dataset.plot,...spec(host.dataset.plot),highlighted);
    }
    const hosts=[...root.querySelectorAll('[data-plot]')];
    hosts.forEach(host=>mount(host,draw));
    root.querySelectorAll('[data-month-mode]').forEach(button=>button.addEventListener('click',()=>{
        mode=button.dataset.monthMode;
        root.querySelectorAll('[data-month-mode]').forEach(b=>b.setAttribute('aria-pressed',String(b===button)));
        root.querySelector('[data-month-total]').textContent=data.monthlyTotals[mode];
        hosts.filter(h=>h.dataset.plot==='monthly').forEach(draw);
    }));
    root.querySelectorAll('[data-unit]').forEach(button=>button.addEventListener('click',()=>{
        root.querySelectorAll('[data-unit]').forEach(b=>b.setAttribute('aria-pressed',String(b===button)));
        root.querySelectorAll('[data-money]').forEach(label=>{label.textContent=label.dataset[button.dataset.unit]});
    }));
});

    document.querySelectorAll('[data-inventory-chart]').forEach(plot => {
        const rows=JSON.parse(plot.dataset.series);
        const kind=plot.dataset.inventoryChart;
        const labels=rows.map(row=>row.label);
        const movements=kind==='movements';
        const category=kind==='category-value';
        const sets=movements
            ? [series('Stock-in',fields(rows,'received'),teal),series('Stock-out',fields(rows,'issued'),slate)]
            : [series(category?'PHP':'Batches',fields(rows,category?'value':'count'),category?rows.map((_,i)=>palette[i%palette.length]):risks)];
        mount(plot.querySelector('[data-chart-frame]'),host=>svgPlot(host,kind,movements?'bar':'doughnut',labels,sets));
    });
})();
