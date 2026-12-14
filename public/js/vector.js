const $=id=>document.getElementById(id), url=$('vs').dataset.url;
const el=(tag,text,cls)=>{const n=document.createElement(tag);if(text!=null)n.textContent=text;if(cls)n.className=cls;return n};
const btn=(text,fn)=>{const n=el('button',text);n.type='button';n.onclick=fn;return n};
const svg=(tag,attrs)=>{const n=document.createElementNS('http://www.w3.org/2000/svg',tag);for(const [k,v] of Object.entries(attrs))n.setAttribute(k,v);return n};
let pid='',vid=null,scene=null,chosen=-1,dirty=false,busy=false,sending=false,mode='edit',zoom=1,files=[],undo=[],redo=[],timer,poll,requestId=0,latest=null;
function notify(msg){clearTimeout(timer);$('notice').textContent=msg;$('notice').hidden=false;timer=setTimeout(()=>$('notice').hidden=true,6500)}
async function api(path,body){
 const headers={Accept:'application/json','X-CSRF-TOKEN':document.querySelector('meta[name=csrf-token]').content};
 if(body && !(body instanceof FormData)){headers['Content-Type']='application/json';body=JSON.stringify(body)}
 const r=await fetch(url+path,{headers,method:body?'POST':'GET',body});
 const result=await r.json().catch(()=>null);
 if(!r.ok||!result)throw Error(r.status>=500?'Server error. Check project storage or the worker log.':result?.message||'Refresh and sign in again.');
 return result;
}
const report=e=>notify(e.message);
const file=(v,t)=>url+'/'+pid+'/file/'+v+'/'+t;
const clone=()=>JSON.stringify(scene);
const blank=()=>({width:1024,height:1536,layers:[]});
function buttons(){
 const locked=busy||sending;
 const cannotGenerate=locked||dirty||!$('model').value;
 $('generate').disabled=cannotGenerate;
 for(const button of $('history').querySelectorAll('.repair-script'))button.disabled=cannotGenerate;
 $('generate').textContent=busy?'Working…':dirty?'Save edits before prompting':'Generate vector ↗';
 $('nodes').disabled=locked||mode!=='edit'||chosen<0||!!scene?.layers[chosen]?.hidden;
 for(const id of ['moveTool','resizeTool','nodes']){
  const button=$(id);
  if(id!=='nodes')button.disabled=locked||mode!=='edit';
  const active=mode==='edit'&&id===tool;
  button.classList.toggle('selected',active);
  button.setAttribute('aria-pressed',String(active));
 }
 $('save').disabled=locked||!dirty||!scene?.layers.length;
 $('undo').disabled=!undo.length||locked;$('redo').disabled=!redo.length||locked;
 $('add').disabled=locked;$('projects').disabled=sending;$('create').disabled=sending;
 for(const n of ['clean','sync'])$(n).disabled=locked||!pid||!hasLocal;
 for(const b of $('formats').children){
  b.disabled=b.dataset.mode!=='edit'&&(!vid||dirty);
  b.classList.toggle('selected',b.dataset.mode===mode);
 }
 $('caption').textContent=dirty?'Unsaved changes':vid?'Version '+vid+(mode==='proof'?' · EPS path preview':''):scene?'Blank canvas':'Vector canvas';
}
let hasLocal=false,tool='moveTool';
function reset(){
 expanded.clear();selectedGroup=null;tool='moveTool';
 scene=null;chosen=-1;vid=null;dirty=false;mode='edit';zoom=1;undo=[];redo=[];
}
function checkpoint(){
 undo.push(clone());if(undo.length>35)undo.shift();redo=[];dirty=true;mode='edit';
}
function change(fn){
 if(busy||sending)return;
 checkpoint();fn();draw();
}
function historyMove(from,to){
 if(!from.length)return;
 to.push(clone());scene=JSON.parse(from.pop());dirty=!!undo.length;selectShape(-1);mode='edit';draw();
}
$('undo').onclick=()=>historyMove(undo,redo);$('redo').onclick=()=>historyMove(redo,undo);
function resize(){
 if(!scene)return;
 const ratio=Math.min(($('stage').clientWidth-48)/scene.width,($('stage').clientHeight-48)/scene.height);
 $('sheet').style.width=scene.width*ratio*zoom+'px';$('sheet').style.height=scene.height*ratio*zoom+'px';
 $('zoom').textContent=zoom===1?'Fit':Math.round(zoom*100)+'%';
}
function updateZoom(){
 if(tool==='resizeTool'&&mode==='edit'&&scene)canvas();else resize();
}
new ResizeObserver(updateZoom).observe($('stage'));
$('plus').onclick=()=>{zoom=Math.min(6,zoom*1.25);updateZoom()};
$('minus').onclick=()=>{zoom=Math.max(.25,zoom/1.25);updateZoom()};
$('zoom').onclick=()=>{zoom=1;updateZoom()};
for(const b of $('formats').children)b.onclick=()=>{mode=b.dataset.mode;draw()};
function transform(o){return 'translate('+o.x+' '+o.y+') scale('+o.scale+')'}
// Preview one translation during the gesture. Commit it once in scene coordinates
// so hidden children, nested groups and fractional offsets stay aligned.
function bindMove(root,handle,target,members,index){
 const single=index!==undefined;
 handle.onpointerdown=e=>{
  if(busy||sending||e.button!==0||!e.isPrimary)return;
  if(single)selectShape(index);
  handle.setPointerCapture(e.pointerId);
  const factor=scene.width/root.getBoundingClientRect().width;
  const initial=target.getAttribute('transform')||'';
  let moved=false,dx=0,dy=0;
  function move(t){
   if(t.pointerId!==e.pointerId)return;
   const x=t.clientX-e.clientX,y=t.clientY-e.clientY;
   if(!moved&&Math.hypot(x,y)<3)return;
   moved=true;
   dx=Math.round(x*factor);dy=Math.round(y*factor);
   if(single)root.querySelector('rect')?.remove();
   target.setAttribute('transform','translate('+dx+' '+dy+') '+initial);
   if(!single)handle.setAttribute('transform','translate('+dx+' '+dy+')');
  }
  function finish(t){
   if(t.pointerId!==e.pointerId)return;
   handle.onpointermove=handle.onpointerup=handle.onlostpointercapture=null;
   if(t.type==='pointerup'){
    move(t);
    if(dx||dy){
     checkpoint();
     for(const layer of members){layer.x+=dx;layer.y+=dy}
    }else if(!single&&!moved){
     const hit=document.elementsFromPoint(t.clientX,t.clientY).find(n=>target.contains(n)&&n.localName==='path');
     if(hit)selectShape(Number(hit.dataset.layer));
    }
   }
   draw();
  }
  handle.onpointermove=move;
  handle.onpointerup=handle.onlostpointercapture=finish;
 };
}
function resizeHandles(root,group,members){
 const box=group.getBBox(),unit=scene.width/root.getBoundingClientRect().width;
 const size=10*unit;
 const outline=svg('rect',{fill:'none',stroke:'#7957fb','stroke-width':1.5,'vector-effect':'non-scaling-stroke','pointer-events':'none'});
 root.append(outline);
 const corners=[];
 function position(x,y,w,h){
  const padX=Math.max(0,(size*2-w)/2),padY=Math.max(0,(size*2-h)/2);
  x-=padX;y-=padY;w+=2*padX;h+=2*padY;
  for(const [key,value] of Object.entries({x,y,width:w,height:h}))outline.setAttribute(key,value);
  for(const {handle,right,bottom} of corners){
   handle.setAttribute('x',Math.max(unit,Math.min(scene.width-size-unit,x+right*w-size/2)));
   handle.setAttribute('y',Math.max(unit,Math.min(scene.height-size-unit,y+bottom*h-size/2)));
  }
 }
 // Scale every member about the opposite corner in document coordinates.
 const min=Math.min(1,Math.max(...members.map(o=>.01/o.scale)));
 const max=Math.min(...members.map(o=>30/o.scale));
 for(const right of [0,1])for(const bottom of [0,1]){
  const handle=svg('rect',{width:size,height:size,rx:2*unit,fill:'#fff',stroke:'#6846ed','stroke-width':1.8,'vector-effect':'non-scaling-stroke'});
  handle.style.cursor=right===bottom?'nwse-resize':'nesw-resize';
  corners.push({handle,right,bottom});root.append(handle);
  handle.onpointerdown=e=>{
   if(busy||sending||e.button!==0||!e.isPrimary)return;
   handle.setPointerCapture(e.pointerId);
   const ax=box.x+(1-right)*box.width,ay=box.y+(1-bottom)*box.height;
   const vx=(2*right-1)*box.width,vy=(2*bottom-1)*box.height;
   const length2=vx*vx+vy*vy;
   let ratio=1;
   function preview(t){
    if(t.pointerId!==e.pointerId||!length2)return;
    const dx=t.clientX-e.clientX,dy=t.clientY-e.clientY;
    const projected=1+unit*(dx*vx+dy*vy)/length2;
    ratio=Math.hypot(dx,dy)<2?1:Math.max(min,Math.min(max,projected));
    const tx=ax*(1-ratio),ty=ay*(1-ratio);
    group.setAttribute('transform','translate('+tx+' '+ty+') scale('+ratio+')');
    position(box.x*ratio+tx,box.y*ratio+ty,box.width*ratio,box.height*ratio);
    $('caption').textContent='Resize · '+Math.round(ratio*100)+'%';
   }
   function finish(t){
    if(t.pointerId!==e.pointerId)return;
    handle.onpointermove=handle.onpointerup=handle.onlostpointercapture=null;
    if(t.type==='pointerup'){
     preview(t);
     if(Math.abs(ratio-1)>1e-8){
      checkpoint();
      for(const o of members){
       o.x=ax+(o.x-ax)*ratio;
       o.y=ay+(o.y-ay)*ratio;
       o.scale=Math.min(30,o.scale*ratio);
      }
     }
    }
    draw();
   }
   handle.onpointermove=preview;
   handle.onpointerup=handle.onlostpointercapture=finish;
  };
 }
 position(box.x,box.y,box.width,box.height);
}
function canvas(){
 const sheet=$('sheet');sheet.replaceChildren();
 if($('recent'))$('recent').hidden=!!pid;
 $('welcome').classList.toggle('has-recent',!pid&&!!$('recent'));
 $('welcome').hidden=!!scene;sheet.hidden=!scene;
 $('start').hidden=!!pid;$('blank').hidden=false;
 $('dims').textContent=scene?scene.width+' × '+scene.height:'';
 if(!scene)return;
 resize();
 if(mode!=='edit'){const image=el('img');image.src=file(vid,mode);image.alt=mode+' preview';sheet.append(image);return}
 const root=svg('svg',{viewBox:'0 0 '+scene.width+' '+scene.height});
 sheet.append(root);
 const resizing=tool==='resizeTool';
 sheet.classList.toggle('resizing',resizing);
 const group=selectedGroup||(resizing&&chosen>=0)?svg('g',{}):null,members=[];
 scene.layers.forEach((o,i)=>{
  let fill=o.fill;
  if(Array.isArray(fill)){
   const [x1,y1,x2,y2,a,b]=fill,grad=svg('linearGradient',{id:'paint'+i,gradientUnits:'userSpaceOnUse',x1,y1,x2,y2});
   grad.append(svg('stop',{'stop-color':a}),svg('stop',{offset:1,'stop-color':b}));root.append(grad);fill='url(#paint'+i+')';
  }
  const path=svg('path',{d:o.d,fill,stroke:o.stroke,'stroke-width':o.width,'stroke-linejoin':'round','stroke-linecap':'round',transform:transform(o)});
  path.dataset.layer=i;
  // Groups are contiguous in paint order, so this wrapper preserves stacking.
  if(group&&(selectedGroup?o.groups?.includes(selectedGroup):i===chosen)){
   if(!members.length)root.append(group);
   members.push(o);group.append(path);
  }else root.append(path);
  if(o.hidden){path.setAttribute('display','none');return}
  if(resizing){
   path.onclick=()=>{if(!busy&&!sending){selectShape(i);draw()}};
   return;
  }
  if(i===chosen){
   const box=path.getBBox();
   root.append(svg('rect',{x:box.x,y:box.y,width:box.width,height:box.height,fill:'none',stroke:'#7957fb','stroke-width':1.5,'vector-effect':'non-scaling-stroke','pointer-events':'none',transform:transform(o)}));
  }
  bindMove(root,path,path,[o],i);
 });
 if(group&&members.some(o=>!o.hidden)){
  if(resizing){resizeHandles(root,group,members);return}
  const box=group.getBBox(),pad=4*scene.width/root.getBoundingClientRect().width;
  const frame=svg('rect',{x:box.x-pad,y:box.y-pad,width:box.width+2*pad,height:box.height+2*pad,
   fill:'transparent',stroke:'#7957fb','stroke-width':1.5,'stroke-dasharray':'6 3','vector-effect':'non-scaling-stroke'});
  frame.style.cursor='move';
  root.append(frame);
  bindMove(root,frame,group,members);
 }
 if(tool==='nodes'&&chosen>=0&&!scene.layers[chosen].hidden&&!busy&&!sending)editNodes(root);
}
const expanded=new Set();
let selectedGroup=null;
function selectShape(i){
 if(i<0&&tool==='nodes')tool='moveTool';
 selectedGroup=null;chosen=i;
 for(const id of scene?.layers[i]?.groups||[])expanded.add(id);
}
// Older scenes have no group metadata. Keep their original stacking order.
function organizeLayers(layers){
 const used=new Set(layers.flatMap(o=>o.groups||[]));
 let serial=0;
 for(let start=0;start<layers.length;){
  if(layers[start].groups?.length){start++;continue}
  let end=start+1;
  while(end<layers.length&&!layers[end].groups?.length)end++;
  if(end-start>24){
   for(let i=start;i<end;i+=24){
    const stop=Math.min(i+24,end);
    let id='Shapes-'+(i+1)+'-'+stop;
    while(used.has(id))id='Set-'+(++serial);
    used.add(id);
    for(let j=i;j<stop;j++)layers[j].groups=[id];
   }
  }
  start=end;
 }
}
// Siblings and their items are front-first. The saved SVG paints back-first.
function reorderLayers(siblings,from,to){
 if(from===to||busy||sending||dirty&&mode!=='edit')return;
 const node=siblings[from],target=siblings[to],layers=scene.layers;
 const start=layers.indexOf(node.items.at(-1));
 const destination=from<to?layers.indexOf(target.items.at(-1)):layers.indexOf(target.items[0])+1-node.items.length;
 change(()=>{
  const moved=layers.splice(start,node.items.length);
  layers.splice(destination,0,...moved);
  if(node.id){selectShape(-1);selectedGroup=node.id}else selectShape(destination);
 });
 $('layers').querySelector('.selected')?.scrollIntoView({block:'nearest'});
}
function orderControls(siblings,index){
 const controls=el('div',null,'vrow layer-order');
 const last=siblings.length-1;
 for(const [label,title,to] of [['Front','Bring to front',0],['↑ Up','Bring forward',index-1],['↓ Down','Send backward',index+1],['Back','Send to back',last]]){
  const b=btn(label,()=>reorderLayers(siblings,index,to));
  b.title=title;b.setAttribute('aria-label',title);
  b.disabled=to===index||to<0||to>last;
  controls.append(b);
 }
 return controls;
}
function layerTree(list){
 const root={children:[]};
 for(let i=scene.layers.length-1;i>=0;i--){
  const shape=scene.layers[i];
  let parent=root;
  for(const id of shape.groups||[]){
   let child=parent.children.at(-1);
   if(child?.id!==id){
    child={id,children:[],items:[]};
    parent.children.push(child);
   }
   child.items.push(shape);
   parent=child;
  }
  parent.children.push({i,shape,items:[shape]});
 }
 let dragged=null,marker=null;
 function clearMarker(){
  marker?.removeAttribute('data-drop');marker=null;
 }
 function row(node,depth,index,siblings){
  const {id,shape,i,items}=node;
  const line=el('div',null,'layer-line');
  line.style.paddingLeft=Math.min(depth,6)*10+'px';
  const label=id?id.replace(/[-_]+/g,' '):shape.name;
  if(id){
   const open=expanded.has(id);
   const toggle=btn(open?'▾':'▸',()=>{
    if(open)expanded.delete(id);else expanded.add(id);
    properties();
   });
   toggle.className='layer-icon';
   toggle.setAttribute('aria-expanded',String(open));
   toggle.setAttribute('aria-label',(open?'Collapse ':'Expand ')+label);
   line.append(toggle);
  }
  const pick=btn(label,()=>{
   if(id){selectShape(-1);selectedGroup=id}else selectShape(i);
   mode='edit';draw();
  });
  pick.title=label;
  if(mode==='edit'&&!busy&&!sending&&siblings.length>1){
   pick.draggable=true;
   pick.ondragstart=e=>{
    dragged={siblings,index};
    e.dataTransfer.effectAllowed='move';
    e.dataTransfer.setData('text/plain',label);
   };
   pick.ondragend=()=>{clearMarker();dragged=null};
   function dropIndex(e){
    const box=line.getBoundingClientRect();
    const below=e.clientY>=box.top+box.height/2;
    return index+Number(below)-Number(dragged.index<index);
   }
   line.ondragover=e=>{
    if(!dragged)return;
    e.preventDefault();e.stopPropagation();clearMarker();
    if(dragged.siblings!==siblings||dragged.index===index||dropIndex(e)===dragged.index){
     e.dataTransfer.dropEffect='none';return;
    }
    e.dataTransfer.dropEffect='move';
    marker=line;
    const box=line.getBoundingClientRect();
    line.dataset.drop=e.clientY<box.top+box.height/2?'above':'below';
   };
   line.ondragleave=e=>{if(marker===line&&!line.contains(e.relatedTarget))clearMarker()};
   line.ondrop=e=>{
    if(!dragged)return;
    e.preventDefault();e.stopPropagation();clearMarker();
    if(dragged.siblings===siblings)reorderLayers(siblings,dragged.index,dropIndex(e));
    dragged=null;
   };
  }
  if(id?selectedGroup===id:i===chosen)pick.className='selected';
  if(shape){
   const sw=el('i');sw.style.background=Array.isArray(shape.fill)?shape.fill[4]:shape.fill;pick.prepend(sw);
  }
  line.append(pick);
  if(id)line.append(el('small',items.length));
  const visible=items.some(o=>!o.hidden);
  const eye=btn('',()=>change(()=>{
   for(const o of items)o.hidden=visible;
   if(visible&&items.includes(scene.layers[chosen]))selectShape(-1);
  }));
  eye.title=(visible?'Hide ':'Show ')+label;
  eye.setAttribute('aria-label',eye.title);
  eye.className='layer-icon';
  eye.disabled=busy||sending;
  const icon=svg('svg',{viewBox:'0 0 24 24',width:15,height:15,fill:'none',stroke:'currentColor','stroke-width':1.8});
  icon.append(svg('path',{d:'M2 12Q12 -3 22 12Q12 27 2 12Z'}),svg('circle',{cx:12,cy:12,r:3}));
  if(!visible){icon.append(svg('path',{d:'M3 3L21 21'}));pick.style.opacity='.55'}
  eye.append(icon);line.append(eye);list.append(line);
  if(id&&expanded.has(id))node.children.forEach((child,j,children)=>row(child,depth+1,j,children));
 }
 root.children.forEach((child,j,children)=>row(child,0,j,children));
 // Keep order controls available even if the selected item's parent is collapsed.
 if(mode==='edit'&&(selectedGroup||chosen>=0)){
  const selection=selectedGroup?scene.layers.find(o=>o.groups?.includes(selectedGroup)):scene.layers[chosen];
  let siblings=root.children;
  for(const group of selection?.groups||[]){
   if(group===selectedGroup)break;
   siblings=siblings.find(n=>n.id===group).children;
  }
  const index=siblings.findIndex(n=>selectedGroup?n.id===selectedGroup:n.i===chosen);
  if(index>=0)return orderControls(siblings,index);
 }
}
function properties(){
 const list=$('layers'),panel=$('props');list.replaceChildren();panel.replaceChildren();
 if(!scene?.layers.length)list.append(el('p','Add a shape or generate artwork to see its layers here.','vempty'));
 const order=scene&&layerTree(list);
 if(!scene||busy||sending)return;
 const o=scene.layers[chosen];
 function control(label,value,type,fn){
  const l=el('label',label),input=el('input');input.type=type;if(type==='number')input.step='any';input.value=type==='number'?Number(value.toFixed(4)):value;
  input.onchange=()=>change(()=>fn(type==='number'?Number(input.value):input.value));l.append(input);return l;
 }
 const grid=el('div',null,'gridprops');
 if(selectedGroup&&mode==='edit'){
  const members=scene.layers.filter(layer=>layer.groups?.includes(selectedGroup));
  panel.append(el('h2',selectedGroup.replace(/[-_]+/g,' ')),order,el('p',members.length+' shapes · '+(tool==='resizeTool'?'Drag a corner to resize the group proportionally.':'Drag inside the frame to move the group. Click a shape to edit it separately.'),'vempty'));
  for(const axis of ['x','y'])grid.append(control('Δ '+axis.toUpperCase(),0,'number',delta=>{
   for(const layer of members)layer[axis]+=delta;
  }));
  panel.append(grid,btn('Canvas',()=>{selectShape(-1);draw()}));
  return;
 }
 if(!o||mode!=='edit'){
  panel.append(el('h2','Canvas'),el('p',tool==='resizeTool'?'Select a group or shape, then drag a corner to resize it.':'Select a group to move it together, or drag a single shape on the canvas.','vempty'));
  if(mode==='edit'){for(const k of ['width','height'])grid.append(control(k,scene[k],'number',v=>scene[k]=Math.max(32,Math.min(4096,Math.round(v)))));panel.append(grid)}
  return;
 }
 panel.append(el('h2',o.name),order);
 for(const k of ['x','y','scale'])grid.append(control(k.toUpperCase(),o[k],'number',v=>o[k]=k==='scale'?Math.max(.01,Math.min(30,v)):v));
 if(Array.isArray(o.fill)){
  for(const j of [4,5])grid.append(control(j===4?'From':'To',o.fill[j],'color',v=>o.fill[j]=v));
 }else grid.append(control('Fill',o.fill==='none'?'#ffffff':o.fill,'color',v=>o.fill=v));
 grid.append(control('Stroke',o.stroke==='none'?'#000000':o.stroke,'color',v=>o.stroke=v),control('Weight',o.width,'number',v=>o.width=Math.max(0,v)));
 panel.append(grid);
 const row=el('div',null,'vrow');
 row.append(btn('No fill',()=>change(()=>o.fill='none')),btn('No stroke',()=>change(()=>o.stroke='none')),btn('Canvas',()=>{chosen=-1;draw()}));
 panel.append(row);
 const path=el('textarea');path.value=o.d;path.setAttribute('aria-label','SVG path');path.onchange=()=>change(()=>o.d=path.value);
 panel.append(path);
 const actions=el('div',null,'vrow');
 actions.append(btn('Duplicate',()=>change(()=>{scene.layers.splice(chosen+1,0,{...structuredClone(o),name:'copy'+Date.now(),x:o.x+15});selectShape(chosen+1)})),btn('Delete',()=>change(()=>{scene.layers.splice(chosen,1);chosen=-1})));
 panel.append(actions);
}
function draw(){
 buttons();canvas();properties();
 const links=$('downloads');links.replaceChildren();
 if(vid&&!dirty)for(const type of ['svg','eps','png','py']){const a=el('a',type.toUpperCase()+' ↓');if(type==='py')a.title='Download generated Python source. Inspect before running.';a.href=file(vid,type)+'?download=1';links.append(a)}
 document.querySelectorAll('[data-version]').forEach(n=>n.classList.toggle('selected',Number(n.dataset.version)===vid));
}
$('blank').onclick=()=>{scene=blank();draw()};
$('add').onchange=e=>{
 const type=e.target.value;e.target.value='';if(!type)return;
 scene??=blank();
 change(()=>{
  const x=Math.round(scene.width/2),y=Math.round(scene.height/2),r=Math.round(Math.min(x,y)*.44);
  const paths={Rectangle:'M'+(x-r)+' '+(y-r)+'h'+2*r+'v'+2*r+'h-'+2*r+'Z',Ellipse:'M'+(x-r)+' '+y+'a'+r+' '+r+' 0 1 0 '+2*r+' 0a'+r+' '+r+' 0 1 0 -'+2*r+' 0Z',Triangle:'M'+x+' '+(y-r)+'l'+r+' '+2*r+'h-'+2*r+'Z',Path:'M'+(x-r)+' '+y+'q'+r+' '+(-r*2)+' '+2*r+' 0Z'};
  scene.layers.push({name:type+'_'+(scene.layers.length+1)+'_'+Date.now().toString(36).slice(-4),d:paths[type],fill:'#7856eb',stroke:'none',width:2,x:0,y:0,scale:1});
  selectShape(scene.layers.length-1);
 });
};
const refDialog=$('referenceDialog'),refView=$('referenceView'),refFull=$('referenceFull');
function zoomReference(actual){
 refView.classList.toggle('actual',actual);
 $('referenceZoom').textContent=actual?'Fit image':'Actual size';
 refView.scrollTo(0,0);
}
function previewReference(source,label){
 $('referenceTitle').textContent=label;
 $('referenceError').hidden=true;
 $('referenceZoom').disabled=false;
 zoomReference(false);
 refFull.hidden=false;
 refFull.alt=label;
 refFull.src=typeof source==='string'?source:URL.createObjectURL(source);
 refDialog.showModal();
}
$('referenceZoom').onclick=refFull.onclick=()=>zoomReference(!refView.classList.contains('actual'));
$('referenceClose').onclick=()=>refDialog.close();
refFull.onerror=()=>{
 if(!refFull.hasAttribute('src'))return;
 refFull.hidden=true;$('referenceError').hidden=false;$('referenceZoom').disabled=true;
};
refDialog.onclick=e=>{
 if(e.target!==refDialog)return;
 const box=refDialog.getBoundingClientRect();
 if(e.clientX<box.left||e.clientX>box.right||e.clientY<box.top||e.clientY>box.bottom)refDialog.close();
};
refDialog.onclose=()=>{
 if(refFull.src.startsWith('blob:'))URL.revokeObjectURL(refFull.src);
 refFull.removeAttribute('src');
};
function referenceButton(source,label){
 const button=btn('',()=>previewReference(source,label));
 button.className='refThumb';button.title='Preview '+label;
 button.setAttribute('aria-label',button.title);
 const image=el('img');image.alt='';
 if(typeof source==='string'){image.loading='lazy';image.src=source}
 else{
  image.onload=image.onerror=()=>URL.revokeObjectURL(image.src);
  image.src=URL.createObjectURL(source);
 }
 button.append(image);
 return button;
}
function refs(){
 $('refs').replaceChildren();
 files.forEach((f,i)=>{
  const item=el('div',null,'refItem');
  const remove=btn('×',()=>{files.splice(i,1);refs()});
  remove.className='removeRef';remove.title='Remove '+f.name;remove.setAttribute('aria-label',remove.title);
  item.append(referenceButton(f,f.name),remove);$('refs').append(item);
 });
}
const imageTypes=['image/jpeg','image/png','image/webp'];
function attach(items){
 for(const f of items){
  if(files.length>=4||!imageTypes.includes(f.type)||f.size>8388608){notify('Use up to 4 JPEG, PNG or WebP images, each up to 8 MB.');continue}
  files.push(f);
 }
 refs();
}
$('images').onchange=e=>{attach(e.target.files);e.target.value=''};
$('attach').onclick=()=>$('images').click();
$('composer').onpaste=e=>{
 const data=e.clipboardData;
 if(!data)return;
 let images=Array.from(data.files).filter(file=>file.type.startsWith('image/'));
 if(!images.length)images=Array.from(data.items||[]).filter(item=>item.kind==='file'&&item.type.startsWith('image/')).map(item=>item.getAsFile()).filter(Boolean);
 if(!images.length)return;
 e.preventDefault();
 attach(images);
};
$('pasteImage').onclick=async()=>{
 const project=pid;
 if(files.length>=4){notify('Remove an image before adding another.');return}
 const fallback=()=>{
  $('prompt').focus();
  notify('Clipboard access unavailable. Paste in the prompt with Ctrl+V or ⌘V.');
 };
 if(!navigator.clipboard?.read){fallback();return}
 $('pasteImage').disabled=true;
 try{
  const items=await navigator.clipboard.read();
  const images=[];
  for(const item of items){
   const type=item.types.find(t=>imageTypes.includes(t));
   if(!type)continue;
   const blob=await item.getType(type);
   images.push(new File([blob],'clipboard-'+(files.length+images.length+1)+'.'+type.split('/')[1],{type}));
   if(files.length+images.length>=4)break;
  }
  if(project!==pid)return;
  if(images.length)attach(images);
  else notify('Copy a JPEG, PNG or WebP image first.');
  $('prompt').focus();
 }catch{
  if(project===pid)fallback();
 }finally{
  $('pasteImage').disabled=false;
 }
};
$('vs').ondragover=e=>e.preventDefault();$('vs').ondrop=e=>{e.preventDefault();attach(e.dataTransfer.files)};
const discard=()=>!dirty||confirm('Discard unsaved changes?');
async function selectVersion(v){
 if(!discard())return;
 const id=++requestId;
 try{
  const response=await api('/'+pid+'/version/'+v);
  if(id!==requestId)return;
  reset();vid=v;scene=response.scene;organizeLayers(scene.layers);draw();
 }catch(e){report(e)}
}
const usd=new Intl.NumberFormat('en-US',{style:'currency',currency:'USD',maximumFractionDigits:10});
const chatUsd=new Intl.NumberFormat('en-US',{style:'currency',currency:'USD',minimumFractionDigits:2,maximumFractionDigits:2});
const thousands=new Intl.NumberFormat('en-US',{maximumFractionDigits:2,useGrouping:false});
function tokenCount(value){
 if(value==null)return '—';
 return value<10?String(value):thousands.format(value/1000)+'K';
}
function tokenLabel(tokens){
 return 'In '+tokenCount(tokens?.input)+' · Out '+tokenCount(tokens?.output);
}
function costLabel(cost,formatter=chatUsd){
 if(cost.usd===null)return 'Cost unavailable';
 return formatter.format(cost.usd)+(cost.partial?' (partial)':'');
}
let reviewing=null,lastShown=null,deciding=false;
const reviewDialog=$('reviewDialog');
function reviewScript(run){
 reviewing={project:pid,id:run.id,digest:run.review.digest};
 lastShown=reviewing.digest;
 $('reviewInfo').textContent='art.py · '+run.model.split('/').pop()+' · '+run.review.code.split('\n').length+' lines';
 $('pythonSource').textContent=run.review.code;
 $('reviewError').textContent='';
 if(!reviewDialog.open)reviewDialog.showModal();
 $('pythonSource').parentElement.scrollTop=0;
}
$('later').onclick=()=>reviewDialog.close();
reviewDialog.oncancel=e=>{if(deciding)e.preventDefault()};
async function decide(decision){
 if(!reviewing||deciding)return;
 const {project,id,digest}=reviewing;
 deciding=true;
 const controls=[$('later'),$('approve'),$('reject')];
 controls.forEach(b=>b.disabled=true);
 try{
  await api('/'+project+'/runs/'+id+'/review',{digest,decision});
  reviewDialog.close();
  if(pid===project)await refresh();
 }catch(e){
  if(reviewDialog.open)$('reviewError').textContent=e.message;else report(e);
  if(pid===project)await refresh().catch(report);
 }finally{deciding=false;controls.forEach(b=>b.disabled=false)}
}
$('approve').onclick=()=>decide('approve');
$('reject').onclick=()=>decide('reject');
async function refresh(auto=false){
 clearTimeout(poll);
 const project=pid;if(!project)return;
 const data=await api('/'+pid);
 if(pid!==project)return;
 const pending=data.runs.find(r=>r.status==='review');
 busy=!!pending||data.runs.some(r=>['queued','running'].includes(r.status));
 if(reviewDialog.open&&pending?.review?.digest!==reviewing?.digest)reviewDialog.close();
 hasLocal=data.local;
 $('projectCost').hidden=false;
 $('projectCost').textContent='Project total · '+costLabel(data.cost,usd);
 $('storageState').textContent=!data.cloud?'Backup pending':hasLocal?'Local + S3':data.runs.some(r=>r.images||r.versions.length)?'S3 only':'New project';
 $('clean').hidden=!data.cloud;$('sync').hidden=data.cloud;
 const list=$('history'),bottom=list.scrollHeight-list.clientHeight-list.scrollTop<60;
 list.replaceChildren();
 if(!data.runs.length)list.append(el('p','Your prompts and saved versions will appear here. Select any step to start a new branch.','vempty'));
 let versions=[];
 for(const r of data.runs){
  const block=el('article',null,'vturn');
  const label=r.model==='manual'?'Editor':r.model.split('/')[1]+' · '+(r.effort==='low'?'Light':'Medium')+(r.calls>1?' · '+r.calls+' calls':'');
  const meta=el('small',label+(r.calls?' · '+costLabel(r.cost):''));
  if(r.calls>1){
   const details=el('details',null,'callCosts'),summary=el('summary');
   summary.append(meta);details.append(summary);
   r.call_costs.forEach((amount,i)=>details.append(el('div','Call '+(i+1)+' · '+costLabel({usd:amount})+' · '+tokenLabel(r.call_tokens[i]))));
   block.append(details);
  }else{
   block.append(meta);
   if(r.calls===1)block.append(el('div',tokenLabel(r.call_tokens[0]),'callCosts'));
  }
  if(r.repair_of)block.append(el('small','Repair of attempt #'+r.repair_of));
  block.append(el('p',r.prompt));
  if(r.base_id)block.append(el('small','From version '+r.base_id+' '));
  for(let j=0;j<r.images;j++)block.append(referenceButton(url+'/'+pid+'/image/'+r.id+'/'+j,'Reference '+(j+1)));
  for(const v of r.versions){
   versions.push(v.id);
   const n=btn('Version '+v.id+(v.step?' · Step '+v.step:''),()=>selectVersion(v.id));n.dataset.version=v.id;
   const img=el('img');img.loading='lazy';img.src=file(v.id,'png');img.alt='';n.prepend(img);block.append(n);
  }
  if(r.status==='review'){
   const inspect=btn('Review Python',()=>reviewScript(r));inspect.className='primary';block.append(inspect);
  }
  if(r.status==='rejected')block.append(el('small','Script rejected · Run stopped'));
  if(r.error||r.status==='rejected')block.append(btn('Reuse prompt',()=>{$('prompt').value=r.prompt;$('prompt').focus()}));
  if(r.error)block.append(el('p',r.error));
  if(r.can_repair){
   const repair=btn('Fix with AI',()=>send(async()=>{
    if(dirty)return;
    await api('/'+pid+'/runs/'+r.id+'/repair',{model:$('model').value,effort:$('effort').value});
    await refresh();
    list.scrollTop=list.scrollHeight;
   }));
   repair.className='primary repair-script';
   repair.title='Send this script, error, original prompt and references using the selected model and thinking level. One paid call.';
   block.append(repair,el('small','Attempt #'+r.id+' · 1 paid call using the selected model'));
  }
  if(['queued','running'].includes(r.status))block.append(el('small',r.status==='queued'?'Waiting for worker…':(r.calls?'Rendering…':'Generating Python…')));
  list.append(block);
 }
 $('count').textContent=versions.length+(versions.length===1?' version':' versions');
 $('archive').hidden=!versions.length;$('archive').href=url+'/'+pid+'/archive';
 const next=versions.at(-1),changed=latest!==next;
 latest=next;
 if(next&&!dirty&&(auto||changed))await selectVersion(next);
 else {buttons();properties();document.querySelectorAll('[data-version]').forEach(n=>n.classList.toggle('selected',Number(n.dataset.version)===vid))}
 if(bottom||auto||changed)list.scrollTop=list.scrollHeight;
 if(pid!==project)return;
 if(pending){
  $('generate').textContent='Awaiting review';
  if(lastShown!==pending.review.digest&&!$('projectDialog').open)reviewScript(pending);
 }
 if(busy&&!pending)poll=setTimeout(()=>refresh().catch(e=>{report(e);poll=setTimeout(()=>refresh().catch(report),4500)}),3000);
}
function projectChoice(id){
 $('projectCost').hidden=true;
 pid=String(id);$('projects').value=pid;
 history.replaceState(null,'',url+(pid?'?project='+pid:''));
}
async function open(id){
 lastShown=null;reviewing=null;reviewDialog.close();
 clearTimeout(poll);requestId++;projectChoice(id);latest=null;busy=false;hasLocal=false;
 reset();files=[];refs();$('prompt').value='';$('archive').hidden=true;$('sync').hidden=true;$('storageState').textContent='';
 $('history').replaceChildren(el('p','Start a project to keep your prompts, references and artwork together.','vempty'));
 draw();if(pid)await refresh(true);
}
$('projects').onchange=e=>{if(!discard()){$('projects').value=pid;return}if(!e.target.value){location.assign(url);return}open(e.target.value).catch(report)};
$('create').onclick=$('start').onclick=()=>{if(discard())$('projectDialog').showModal()};
$('cancel').onclick=()=>$('projectDialog').close();
async function create(name){
 const p=await api('',{name});
 $('projects').add(new Option(p.name,p.id),1);projectChoice(p.id);
}
$('newForm').onsubmit=async e=>{
 e.preventDefault();const name=$('projectName').value.trim();if(!name)return;
 $('projectDialog').close();
 try{await create(name);await open(pid);$('projectName').value='';$('prompt').focus({preventScroll:true})}catch(e){report(e)}
};
async function send(action){
 if(busy||sending)return;
 sending=true;buttons();properties();
 try{
  if(!pid)await create($('prompt').value.trim().slice(0,65)||'Untitled vector');
  await action();
 }catch(e){report(e)}
 finally{sending=false;buttons();properties()}
}
$('composer').onsubmit=e=>{
 e.preventDefault();if(dirty||!$('prompt').value.trim())return;
 const form=new FormData();
 for(const id of ['prompt','model','effort'])form.append(id,$(id).value);
 if(vid)form.append('base_id',vid);
 files.forEach(f=>form.append('images[]',f));
 send(async()=>{
  await api('/'+pid+'/run',form);
  $('prompt').value='';files=[];refs();await refresh();
 });
};
$('save').onclick=()=>send(async()=>{
 const v=await api('/'+pid+'/edit',{base_id:vid,scene});
 dirty=false;await refresh(true);notify('Saved version '+v.id);
});
for(const action of ['clean','sync'])$(action).onclick=()=>{
 if(action==='clean'&&!confirm('Verify S3 backups and remove this project’s local files? Versions stay on S3. Local LLM logs and failed scripts will be permanently deleted.'))return;
 send(async()=>{await api('/'+pid+'/'+action,{});await refresh();notify(action==='clean'?'Local copies cleared. S3 files retained.':'Backup updated.')});
};
window.addEventListener('beforeunload',e=>{if(dirty){e.preventDefault();e.returnValue=''}});
const requested=new URLSearchParams(location.search).get('project');
open([...$('projects').options].some(o=>o.value===requested)?requested:'').catch(report);

$('sample').onclick=()=>{
 reset();scene=blank();
 change(()=>{
  const shapes=[
   ['Sky','M0 0L960 0L960 640L0 640Z',[0,0,0,640,'#704fe7','#ffac89']],
   ['Sun','M480 290a145 145 0 1 0 290 0a145 145 0 1 0 -290 0Z','#fff0ca'],
   ['Horizon','M0 320C320 149 385 551 960 266L960 640L0 640Z','#ac589c'],
   ['Hills','M0 244C245 289 430 605 960 366L960 640L0 640Z','#5737ac'],
   ['Valley','M0 477C379 589 661 207 960 467L960 640L0 640Z','#281866'],
   ['Star','M171 80L178 104L202 111L178 118L171 142L164 118L140 111L164 104Z','#ffffff']
  ];
  scene={width:960,height:640,layers:shapes.map(([name,d,fill])=>({name,d,fill,x:0,y:0,scale:1,stroke:'none',width:1}))};
  selectShape(4);
 });
};
for(const id of ['moveTool','resizeTool','nodes'])$(id).onclick=()=>{
 tool=id==='nodes'&&tool===id?'moveTool':id;
 draw();
};
function editNodes(root){
 const o=scene.layers[chosen], path=root.querySelectorAll('path')[chosen];
 if(!o||!path)return;
 const tokens=o.d.match(/[a-zA-Z]|[-+]?(?:\d*\.)?\d+(?:[Ee][-+]?\d+)?/g)||[];
 if(tokens.length>1600){$('caption').textContent='Complex curve · edit the SVG path field';return}
 const scale=scene.width/root.getBoundingClientRect().width/o.scale;
 let op,points=[];
 for(let i=0;i<tokens.length;){
  if(/^[a-zA-Z]$/.test(tokens[i]))op=tokens[i++];
  if(op==='Z'){op=null;continue}
  const length={M:2,L:2,C:6,Q:4}[op];
  if(!length||i+length>tokens.length||tokens.slice(i,i+length).some(n=>!Number.isFinite(+n))){
   $('caption').textContent='Nodes support absolute M, L, C and Q paths.';return
  }
  for(let k=0;k<length;k+=2)points.push([i+k,k!==length-2]);
  i+=length;
 }
 const group=svg('g',{transform:transform(o)});root.append(group);
 for(const [index,control] of points){
  const handle=svg('circle',{cx:tokens[index],cy:tokens[index+1],r:scale*(control?4:5),fill:control?'#f7b041':'#ffffff',stroke:'#6644e7','stroke-width':scale*1.6});
  handle.style.cursor='crosshair';group.append(handle);
  handle.onpointerdown=e=>{
   if(e.button!==0)return;
   handle.setPointerCapture(e.pointerId);
   const inverse=group.getScreenCTM().inverse();let moved=false;
   handle.onpointermove=t=>{
    if(!moved){checkpoint();moved=true}
    const p=new DOMPoint(t.clientX,t.clientY).matrixTransform(inverse);
    tokens[index]=Math.round(p.x*10)/10;tokens[index+1]=Math.round(p.y*10)/10;
    handle.setAttribute('cx',tokens[index]);handle.setAttribute('cy',tokens[index+1]);
    o.d=tokens.join(' ');path.setAttribute('d',o.d);
   };
   handle.onlostpointercapture=()=>{handle.onpointermove=null;draw()};
  };
 }
}
