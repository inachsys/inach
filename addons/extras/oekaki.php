<?php

declare(strict_types=1);

/* Oekaki: a "Draw" button under the file drop zone; the drawing is attached to the post as a PNG. */
function extras_oekaki(string $html): string
{
    if (!str_contains($html, '</head>') || (!str_contains($html, 'id="dropzone"') && !str_contains($html, 'qr.js'))) {
        return $html;
    }
    $snippet = <<<'HTML'
<style>
.xOekBtn{display:block;margin:.4em 0 .2em}
.xOek{text-align:left;max-width:96vw;max-height:94vh;overflow:auto}
.xOek h3{margin:0 0 .5em}
.xOekBar{display:flex;flex-wrap:wrap;gap:.4em;align-items:center;margin-bottom:.5em}
.xOekBar button,.xOekBar select{min-height:32px}
.xOekBar button[aria-pressed="true"]{outline:2px solid currentColor;font-weight:bold}
.xOekSw{width:24px;height:24px;min-height:24px !important;padding:0;border:1px solid #555;cursor:pointer}
.xOekCanvas{display:block;background:#fff;border:1px solid #888;cursor:crosshair;touch-action:none;max-width:100%;height:auto}
.xOekFoot{display:flex;gap:.5em;justify-content:flex-end;margin-top:.6em}
</style>
<script>
(function(){
var SW=['#000000','#ffffff','#7f7f7f','#c0392b','#e67e22','#f1c40f','#27ae60','#16a085','#2980b9','#8e44ad','#f78fb3','#8b5a2b'];
var st=null;
function el(t,a,txt){var e=document.createElement(t);for(var k in a)e.setAttribute(k,a[k]);if(txt)e.textContent=txt;return e;}
function open(){
 if(st)return;
 var ov=el('div',{'class':'modalPanel xOekOverlay'});
 var cell=el('div',{style:'display:table-cell;vertical-align:middle'});
 var box=el('div',{'class':'modalDecorationPanel xOek',role:'dialog','aria-label':'Oekaki drawing'});
 box.appendChild(el('h3',{},'Draw something'));
 var bar=el('div',{'class':'xOekBar'});
 var tools={};
 ['pen','eraser','fill'].forEach(function(t){var b=el('button',{type:'button','aria-pressed':t==='pen'?'true':'false'},t==='pen'?'Pen':t==='eraser'?'Eraser':'Fill');b.onclick=function(){setTool(t);};tools[t]=b;bar.appendChild(b);});
 var sizeL=el('label',{},'Size ');var size=el('input',{type:'range',min:'1',max:'40',value:'4'});sizeL.appendChild(size);bar.appendChild(sizeL);
 var colL=el('label',{},'Color ');var col=el('input',{type:'color',value:'#000000'});colL.appendChild(col);bar.appendChild(colL);
 SW.forEach(function(c){var b=el('button',{type:'button','class':'xOekSw',title:c,'aria-label':'Color '+c,style:'background:'+c});b.onclick=function(){col.value=c;if(st.tool==='eraser')setTool('pen');};bar.appendChild(b);});
 var undo=el('button',{type:'button'},'Undo');var redo=el('button',{type:'button'},'Redo');var clr=el('button',{type:'button'},'Clear');
 var dimL=el('label',{},'Canvas ');var dim=el('select',{});['300x300','400x400','500x500','640x480'].forEach(function(v){var o=el('option',{value:v},v.replace('x','\u00d7'));if(v==='400x400')o.selected=true;dim.appendChild(o);});dimL.appendChild(dim);
 [undo,redo,clr,dimL].forEach(function(x){bar.appendChild(x);});
 box.appendChild(bar);
 var cv=el('canvas',{'class':'xOekCanvas',width:'400',height:'400'});box.appendChild(cv);
 var foot=el('div',{'class':'xOekFoot'});var cancel=el('button',{type:'button'},'Cancel');var attach=el('button',{type:'button'},'Attach to post');
 foot.appendChild(cancel);foot.appendChild(attach);box.appendChild(foot);
 cell.appendChild(box);ov.appendChild(cell);document.body.appendChild(ov);
 var cx=cv.getContext('2d');
 st={ov:ov,cv:cv,cx:cx,tool:'pen',undo:[],redo:[],drawing:false,last:null,dirty:false};
 function blank(){cx.fillStyle='#ffffff';cx.fillRect(0,0,cv.width,cv.height);}
 blank();
 function setTool(t){st.tool=t;for(var k in tools)tools[k].setAttribute('aria-pressed',k===t?'true':'false');}
 function snap(){st.undo.push(cx.getImageData(0,0,cv.width,cv.height));if(st.undo.length>30)st.undo.shift();st.redo=[];st.dirty=true;}
 function pos(e){var r=cv.getBoundingClientRect();return {x:(e.clientX-r.left)*cv.width/r.width,y:(e.clientY-r.top)*cv.height/r.height};}
 function hex(h){h=h.replace('#','');return [parseInt(h.substr(0,2),16),parseInt(h.substr(2,2),16),parseInt(h.substr(4,2),16)];}
 function fill(x,y){
  x=Math.floor(x);y=Math.floor(y);var w=cv.width,h=cv.height;if(x<0||y<0||x>=w||y>=h)return;
  var img=cx.getImageData(0,0,w,h),d=img.data,i0=(y*w+x)*4,t=[d[i0],d[i0+1],d[i0+2]],c=hex(col.value);
  if(Math.abs(t[0]-c[0])+Math.abs(t[1]-c[1])+Math.abs(t[2]-c[2])<3)return;
  function same(i){return Math.abs(d[i]-t[0])+Math.abs(d[i+1]-t[1])+Math.abs(d[i+2]-t[2])<=48;}
  var seen=new Uint8Array(w*h),stack=[x,y];
  while(stack.length){var py=stack.pop(),px=stack.pop(),p=py*w+px;if(seen[p])continue;
   var lx=px;while(lx>0&&!seen[p-(px-lx)-1]&&same((p-(px-lx)-1)*4))lx--;
   var rx=px;while(rx<w-1&&!seen[p+(rx-px)+1]&&same((p+(rx-px)+1)*4))rx++;
   for(var xx=lx;xx<=rx;xx++){var q=py*w+xx;seen[q]=1;d[q*4]=c[0];d[q*4+1]=c[1];d[q*4+2]=c[2];d[q*4+3]=255;
    if(py>0&&!seen[q-w]&&same((q-w)*4))stack.push(xx,py-1);
    if(py<h-1&&!seen[q+w]&&same((q+w)*4))stack.push(xx,py+1);}
  }
  cx.putImageData(img,0,0);
 }
 function line(a,b,pr){cx.strokeStyle=st.tool==='eraser'?'#ffffff':col.value;cx.lineWidth=Math.max(1,size.value*(pr||1));cx.lineCap='round';cx.lineJoin='round';
  cx.beginPath();cx.moveTo(a.x,a.y);cx.lineTo(b.x,b.y);cx.stroke();}
 cv.addEventListener('pointerdown',function(e){e.preventDefault();var p=pos(e);snap();
  if(st.tool==='fill'){fill(p.x,p.y);return;}
  st.drawing=true;st.last=p;cv.setPointerCapture(e.pointerId);line(p,{x:p.x+0.01,y:p.y},e.pointerType==='pen'?(e.pressure||0.5)*2:1);});
 cv.addEventListener('pointermove',function(e){if(!st.drawing)return;var p=pos(e);line(st.last,p,e.pointerType==='pen'?(e.pressure||0.5)*2:1);st.last=p;});
 function up(){st.drawing=false;}
 cv.addEventListener('pointerup',up);cv.addEventListener('pointercancel',up);
 undo.onclick=function(){if(!st.undo.length)return;st.redo.push(cx.getImageData(0,0,cv.width,cv.height));cx.putImageData(st.undo.pop(),0,0);};
 redo.onclick=function(){if(!st.redo.length)return;st.undo.push(cx.getImageData(0,0,cv.width,cv.height));cx.putImageData(st.redo.pop(),0,0);};
 clr.onclick=function(){snap();blank();};
 dim.onchange=function(){if(st.dirty&&!confirm('Changing the canvas size clears your drawing. Continue?')){dim.value=cv.width+'x'+cv.height;return;}
  var s=dim.value.split('x');cv.width=+s[0];cv.height=+s[1];st.undo=[];st.redo=[];st.dirty=false;blank();};
 function close(){document.removeEventListener('keydown',keys);ov.parentNode&&ov.parentNode.removeChild(ov);st=null;}
 function keys(e){if(e.key==='Escape'){cancel.onclick();}
  else if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()==='z'){e.preventDefault();(e.shiftKey?redo:undo).onclick();}
  else if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()==='y'){e.preventDefault();redo.onclick();}}
 document.addEventListener('keydown',keys);
 cancel.onclick=function(){if(st.dirty&&!confirm('Throw away this drawing?'))return;close();};
 attach.onclick=function(){
  if(!window.postCommon||!postCommon.addSelectedFile){alert('Drawing can only be attached from a posting form.');return;}
  cv.toBlob(function(b){
   var f;try{f=new File([b],'oekaki-'+Date.now()+'.png',{type:'image/png'});}catch(x){f=b;f.name='oekaki.png';}
   postCommon.addSelectedFile(f);close();
  },'image/png');
 };
 tools.pen.focus();
}
function addBtn(z){
 if(!z||z.getAttribute('data-oek'))return;z.setAttribute('data-oek','1');
 var b=el('button',{type:'button','class':'xOekBtn',title:'Draw a picture and attach it'},'Draw (oekaki)');
 b.onclick=open;z.parentNode.insertBefore(b,z.nextSibling);
}
function scan(){addBtn(document.getElementById('dropzone'));addBtn(document.getElementById('dropzoneQr'));}
function start(){scan();new MutationObserver(scan).observe(document.body,{childList:true,subtree:true});}
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',start);else start();
})();
</script>
HTML;
    $pos = strripos($html, '</head>');
    return substr($html, 0, $pos) . $snippet . substr($html, $pos);
}
