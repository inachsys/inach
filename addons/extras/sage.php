<?php

declare(strict_types=1);

/* Sage checkbox under the Subject field (fills the E-mail field), and a SAGE! label on saged posts. */
function extras_sage(string $html): string
{
    if (!str_contains($html, '</head>')) {
        return $html;
    }
    // Server-side label for posts whose e-mail is "sage".
    $html = (string) preg_replace('#(<a\b[^>]*\bhref="mailto:sage"[^>]*>.*?</a>)#is', '$1 <span class="xSage">SAGE!</span>', $html);
    if (!str_contains($html, 'divMessage') && !str_contains($html, 'fieldEmail')) {
        return $html;
    }
    $snippet = <<<'HTML'
<style>
.xSage{color:#d00;font-weight:bold;margin-left:.2em}
.xSageBox{display:inline-block !important;width:auto !important;white-space:nowrap;font-size:.9em;cursor:pointer;vertical-align:middle}
</style>
<script>
(function(){
function fields(){return [document.getElementById('fieldEmail'),document.getElementById('qremail')].filter(Boolean);}
function setAll(on){
 fields().forEach(function(f){f.value=on?'sage':(f.value.toLowerCase()==='sage'?'':f.value);});
 document.querySelectorAll('.xSageCheck').forEach(function(c){c.checked=on;});
}
function addBox(f){
 if(f.getAttribute('data-sage'))return;
 var qr=f.id==='qremail', subj=document.getElementById(qr?'qrsubject':'fieldSubject'), row=subj&&subj.closest('tr');
 if(!row)return;
 f.setAttribute('data-sage','1');
 var c=document.createElement('input');c.type='checkbox';c.className='xSageCheck';c.checked=f.value.toLowerCase()==='sage';
 c.onchange=function(){setAll(c.checked);};
 f.addEventListener('input',function(){var on=f.value.trim().toLowerCase()==='sage';document.querySelectorAll('.xSageCheck').forEach(function(x){x.checked=on;});});
 var l=document.createElement('label');l.className='xSageBox';l.title='Post without bumping the thread';
 l.appendChild(c);l.appendChild(document.createTextNode(' sage'));
 var tr=document.createElement('tr');tr.className='xSageRow';
 if(qr){var td=document.createElement('td');td.colSpan=2;td.appendChild(l);tr.appendChild(td);}
 else{var th=document.createElement('th');th.textContent='Sage';var td2=document.createElement('td');td2.appendChild(l);tr.appendChild(th);tr.appendChild(td2);}
 row.parentNode.insertBefore(tr,row.nextSibling);
}
function label(root){
 if(!root.querySelectorAll)return;
 root.querySelectorAll('a[href]').forEach(function(a){
  if(a.getAttribute('href').toLowerCase()!=='mailto:sage')return;
  var n=a.nextSibling;while(n&&n.nodeType===3&&!n.textContent.trim())n=n.nextSibling;
  if(n&&n.classList&&n.classList.contains('xSage'))return;
  var s=document.createElement('span');s.className='xSage';s.textContent='SAGE!';
  a.parentNode.insertBefore(document.createTextNode(' '),a.nextSibling);
  a.parentNode.insertBefore(s,a.nextSibling.nextSibling);
 });
}
function scan(){fields().forEach(addBox);}
function start(){
 scan();label(document);
 new MutationObserver(function(ms){scan();ms.forEach(function(m){m.addedNodes.forEach(label);});}).observe(document.body,{childList:true,subtree:true});
}
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',start);else start();
})();
</script>
HTML;
    $pos = strripos($html, '</head>');
    return substr($html, 0, $pos) . $snippet . substr($html, $pos);
}
