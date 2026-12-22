(function () {
  'use strict';
  var text = window.SBSPAMGUARDTurnstileText || {"apiTimeout": "The security verification script did not initialize in time. Check your network or script optimization settings.", "apiFailed": "Could not load the security verification script. Check your network or blocking extensions.", "prepare": "Preparing security verification.", "retry": "Retry security verification", "prepareAgain": "Preparing security verification again.", "beforeWriting": "Complete security verification before writing.", "beforeSave": "Complete security verification before saving.", "verified": "Security verification complete", "server": "Verifying on the server.", "entry": "Entry verification complete", "expired": "Verification expired; checking again.", "timeout": "Security verification timed out. Try again.", "error": "Security verification error%s. Try again.", "settings": "Check your Turnstile settings or connection."};
  var c=window.SBSPAMGUARDTS;if(!c)return;
  var states=new WeakMap(), loading=false, scheduled=false, apiReady=false, apiTimer=null, apiDeadline=0, readyObject=null, ownedScript=null, generation=0;
  function field(f,n){return f.querySelector('[name="'+n+'"]');}
  function val(f,n){var e=field(f,n);return e?e.value:'';}
  function identify(f){
    var id=f.id||'', action=val(f,'action'), url=f.getAttribute('action')||'', name=f.name||'';
    if(id==='registerform')return 'register';
    if(id==='loginform')return 'login';
    if(id==='commentform' && field(f,'comment_post_ID'))return 'wp_comment';
    if(action==='sbfe_save_post'||(f.classList.contains('sbfe-form')&&field(f,'sbfe_type')))return Number(val(f,'sbfe_post_id'))?'sbfe_edit':'sbfe';
    if(action==='kboard_editor_execute')return Number(val(f,'uid'))?'kboard_edit':'kboard';
    if(/kboard_comment_(insert|update)/.test(url+' '+action) || field(f,'kboard-comments-execute-nonce'))return /kboard_comment_update/.test(url+' '+action)?'kboard_comment_edit':'kboard_comment';
    if(/_form_board_write$/.test(id||name)&&field(f,'board_name'))return val(f,'board_action')==='modify'?'mangboard_edit':'mangboard';
    if(/_form_comment_(write|reply|modify)$/.test(id||name))return /_modify$/.test(id||name)?'mangboard_comment_edit':'mangboard_comment';
    if(f.classList.contains('elementor-form'))return 'elementor';
    return '';
  }
  function allowed(f,target){
    var type=target.indexOf('kboard')===0?'kboard':target.indexOf('mangboard')===0?'mangboard':'';
    if(!type||!c.scopes||!c.scopes[type])return true;
    var b=val(f,type==='kboard'?'board_id':'board_name');
    if(!b&&type==='mangboard')b=(f.id||f.name||'').replace(/_form_(?:comment|board)_.*$/,'');
    // KBoard comment skins may omit the board ID; server enforces actual board scope.
    return !b||c.scopes[type].indexOf(b)!==-1;
  }
  function hidden(f,name){var e=document.createElement('input');e.type='hidden';e.name=name;f.appendChild(e);return e;}
  function pendingNotice(message){
    document.querySelectorAll('form').forEach(function(f){var s=states.get(f);if(s&&s.id===null&&s.phase!=='done'&&s.phase!=='outage'){s.status.textContent=message;s.retry.hidden=false;s.outageButton.hidden=c.outagePolicy!=='allow';}});
  }
  function stopWait(){clearInterval(apiTimer);apiTimer=null;loading=false;}
  function ready(gen){
    if(gen!==generation||!window.turnstile||typeof window.turnstile.render!=='function')return;
    apiReady=true;stopWait();renderAll();
  }
  function failed(gen,message){
    if(gen!==generation||apiReady)return;stopWait();generation++;readyObject=null;
    if(ownedScript){ownedScript.remove();ownedScript=null;}
    pendingNotice(message);
  }
  function checkReady(gen){
    if(gen!==generation||!loading)return;
    var t=window.turnstile;
    if(t&&typeof t.render==='function'){
      if(typeof t.ready!=='function'){ready(gen);return;}
      if(readyObject!==t){readyObject=t;try{t.ready(function(){ready(gen);});}catch(e){readyObject=null;}}
    }
    if(loading&&Date.now()>=apiDeadline)failed(gen,text.apiTimeout);
  }
  function api(){
    if(apiReady&&window.turnstile&&typeof window.turnstile.render==='function'){renderAll();return;}
    if(loading)return;loading=true;apiReady=false;readyObject=null;var gen=++generation;
    apiDeadline=Date.now()+15000;apiTimer=setInterval(function(){checkReady(gen);},150);
    // Cloudflare's documented explicit onload callback is independent of the script load event.
    window.sbspamguardTurnstileApiLoaded=function(){ready(gen);};
    var existing=document.querySelector('script[src*="challenges.cloudflare.com/turnstile/v0/api.js"]');
    if(!existing&&!window.turnstile){
      var script=document.createElement('script');ownedScript=script;
      script.setAttribute('data-cfasync','false');script.src='https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&onload=sbspamguardTurnstileApiLoaded';script.async=true;
      script.onload=function(){checkReady(gen);};
      script.onerror=function(){failed(gen,text.apiFailed);};
      document.head.appendChild(script);
    }
    checkReady(gen);
  }
  function lock(s,on){
    if(on){if(s.locked&&s.locked.length)return;s.locked=[];Array.prototype.forEach.call(s.form.children,function(e){if(e===s.box||e.tagName==='INPUT'&&e.type==='hidden'||e.hasAttribute('inert'))return;e.setAttribute('inert','');s.locked.push(e);});}
    else{(s.locked||[]).forEach(function(e){e.removeAttribute('inert');});s.locked=[];}
  }
  function make(f,target){
    var box=document.createElement('div');box.className='sbspamguard-ts-box';box.style.cssText='margin:12px 0;max-width:100%;display:flex;flex-direction:column;align-items:'+(c.align==='center'?'center':c.align==='right'?'flex-end':'flex-start');
    // WordPress floats the remember-me row. Clear it so the login challenge
    // occupies a full, independent row before the submit button.
    if(target==='login'){box.style.clear='both';box.style.width='100%';box.style.boxSizing='border-box';box.style.float='none';}
    var status=document.createElement('div');status.className='sbspamguard-ts-status';status.setAttribute('role','status');status.style.cssText='font-size:13px;margin-bottom:6px;';status.textContent=text.prepare;
    var widget=document.createElement('div');var retry=document.createElement('button');retry.type='button';retry.textContent=text.retry;retry.className='sbspamguard-ts-retry';retry.hidden=true;box.appendChild(status);box.appendChild(widget);box.appendChild(retry);
    var outageButton=document.createElement('button');outageButton.type='button';outageButton.textContent=text.outageCheck||'Check service availability';outageButton.className='sbspamguard-ts-retry';outageButton.hidden=true;box.appendChild(outageButton);
    var timing=c.targets[target];if(timing==='submit'){
      // Append within form: native submit and jQuery serialization both include the token.
      var button=f.querySelector('button[type="submit"],input[type="submit"]');if(button){var anchor=button;while(anchor.parentNode&&anchor.parentNode!==f)anchor=anchor.parentNode;if(anchor.parentNode===f)f.insertBefore(box,anchor);else f.appendChild(box);}else f.appendChild(box);
    }else f.insertBefore(box,f.firstChild);
    var s={form:f,target:target,timing:timing,box:box,status:status,widget:widget,retry:retry,token:hidden(f,'sbspamguard_ts_token'),ticket:hidden(f,'sbspamguard_ts_ticket'),outageTicket:hidden(f,'sbspamguard_ts_outage_ticket'),outageButton:outageButton,phase:timing==='submit'?'save':'entry',id:null,locked:[]};states.set(f,s);
    outageButton.addEventListener('click',function(){checkOutage(s);});
    retry.addEventListener('click',function(){retry.hidden=true;outageButton.hidden=true;s.status.textContent=text.prepareAgain;if(s.id!==null){restart(s);}else{api();}});
    if(s.phase==='entry')lock(s,true);api();return s;
  }
  function checkOutage(s){
    if(c.outagePolicy!=='allow'||s.outageBusy)return;
    s.outageBusy=true;s.retry.disabled=true;s.outageButton.disabled=true;s.status.textContent=text.outageChecking;
    var data=new URLSearchParams({action:'sbspamguard_ts_outage',target:s.target});
    var controller=new AbortController(),timer=setTimeout(function(){controller.abort();},12000);
    fetch(c.ajax,{method:'POST',credentials:'same-origin',body:data,signal:controller.signal}).then(function(r){return r.json();}).then(function(r){
      if(!s.form.isConnected)return;
      if(!r.success||!r.data||!r.data.ticket)throw Error('outage');
      clearTimeout(s.expiry);s.token.value='';s.ticket.value='';s.outageTicket.value=r.data.ticket;s.phase='outage';
      if(s.id!==null&&window.turnstile){try{window.turnstile.remove(s.id);}catch(e){}}s.id=null;s.widget.textContent='';lock(s,false);
      s.status.textContent=text.outageGranted;s.retry.hidden=true;s.outageButton.hidden=true;
      s.expiry=setTimeout(function(){restart(s);},Math.max(1,r.data.expires-5)*1000);
    }).catch(function(){s.status.textContent=text.outageDenied;s.outageButton.hidden=false;}).finally(function(){clearTimeout(timer);s.outageBusy=false;s.retry.disabled=false;s.outageButton.disabled=false;});
  }
  function reset(s){s.token.value='';if(s.id!==null&&window.turnstile){try{window.turnstile.reset(s.id);}catch(e){}}}
  function draw(s){if(s.id!==null||!apiReady||!window.turnstile||(s.phase==='done'||s.phase==='outage'))return;s.retry.hidden=true;s.outageButton.hidden=true;
    var entry=s.phase==='entry';s.status.textContent=entry?text.beforeWriting:text.beforeSave;
    try{s.id=window.turnstile.render(s.widget,{sitekey:c.siteKey,action:(entry?'sbg_e_':'sbg_')+s.target,theme:c.theme,appearance:entry?'always':c.appearance, 'response-field':false,'refresh-expired':'auto','refresh-timeout':'auto',callback:function(token){
      if(!s.form.isConnected||s.phase==='outage')return;if(!entry){s.token.value=token;s.retry.hidden=true;s.status.textContent=text.verified;s.outageButton.hidden=true;return;}
      s.status.textContent=text.server;
      var data=new URLSearchParams();data.set('action','sbspamguard_ts_entry');data.set('target',s.target);data.set('token',token);
      fetch(c.ajax,{method:'POST',credentials:'same-origin',body:data}).then(function(r){return r.json();}).then(function(r){if(!s.form.isConnected||s.phase==='outage')return;if(!r.success||!r.data.ticket)throw Error(r.data&&r.data.message||c.message);s.ticket.value=r.data.ticket;lock(s,false);window.turnstile.remove(s.id);s.id=null;s.widget.textContent='';s.status.textContent=text.entry;s.phase=s.timing==='both'?'save':'done';if(s.phase==='save')draw(s);clearTimeout(s.expiry);s.expiry=setTimeout(function(){restart(s);},Math.max(10,r.data.expires-5)*1000);}).catch(function(err){if(s.phase==='outage')return;s.status.textContent=err.message||c.message;s.outageButton.hidden=c.outagePolicy!=='allow';s.retry.hidden=false;s.token.value='';});
    },'expired-callback':function(){if(s.phase==='outage')return;s.token.value='';s.status.textContent=text.expired;},'timeout-callback':function(){if(s.phase==='outage')return;s.token.value='';s.status.textContent=text.timeout;s.retry.hidden=false;s.outageButton.hidden=c.outagePolicy!=='allow';},'error-callback':function(code){if(s.phase==='outage')return true;s.token.value='';var key=String(code||'');s.status.textContent=(/^(110100|110110|400020|400070)$/.test(key)?text.badSiteKey:/^(110200|400021)$/.test(key)?text.badHostname:key==='200500'?text.iframeError:text.error.replace('%s',''))+(/^[0-9]{6}$/.test(key)?' ('+key+')':'');s.retry.hidden=false;s.outageButton.hidden=c.outagePolicy!=='allow';return true;}});}catch(e){s.status.textContent=text.settings;s.retry.hidden=false;s.outageButton.hidden=c.outagePolicy!=='allow';}
  }
  function restart(s){if(!s.form.isConnected)return;clearTimeout(s.expiry);s.ticket.value='';s.token.value='';s.outageTicket.value='';s.outageButton.hidden=true;if(s.id!==null&&window.turnstile){try{window.turnstile.remove(s.id);}catch(e){}}s.id=null;s.widget.textContent='';s.phase=s.timing==='submit'?'save':'entry';if(s.phase==='entry')lock(s,true);api();}
  function renderAll(){document.querySelectorAll('form').forEach(function(f){var s=states.get(f);if(s)draw(s);});}
  function scan(){scheduled=false;document.querySelectorAll('form').forEach(function(f){if(states.has(f))return;var target=identify(f);if(target&&c.targets[target]&&allowed(f,target))make(f,target);});}
  function schedule(){if(!scheduled){scheduled=true;requestAnimationFrame(scan);}}
  document.addEventListener('submit',function(e){var s=states.get(e.target);if(!s)return;if(s.outageTicket.value)return;if((s.timing!=='submit'&&!s.ticket.value)||(s.timing!=='open'&&!s.token.value)){e.preventDefault();e.stopImmediatePropagation();if(s.retry.hidden)s.status.textContent=c.message;s.box.scrollIntoView({block:'nearest'});}},true);
  // A normal failed AJAX save consumes the token; refresh without deleting text.
  // Match the submitted token, not unrelated AJAX requests or other forms.
  function tokenFrom(data,name){if(!data)return '';if(typeof data.get==='function')return data.get(name)||'';if(typeof data==='string')return new URLSearchParams(data).get(name)||'';if(typeof data==='object')return data[name]||'';return '';}
  function bindAjax(){if(!window.jQuery||bindAjax.done)return;bindAjax.done=true;window.jQuery(document).on('ajaxComplete.sbspamguardTS',function(e,xhr,settings){var token=tokenFrom(settings.data,'sbspamguard_ts_token'),ticket=tokenFrom(settings.data,'sbspamguard_ts_ticket'),outage=tokenFrom(settings.data,'sbspamguard_ts_outage_ticket');if(!token&&!ticket&&!outage)return;document.querySelectorAll('form').forEach(function(f){var s=states.get(f);if(s&&((token&&s.token.value===token)||(ticket&&s.ticket.value===ticket)||(outage&&s.outageTicket.value===outage)))restart(s);});});}
  function boot(){scan();bindAjax();new MutationObserver(schedule).observe(document.body,{childList:true,subtree:true});}
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',boot);else boot();
  window.addEventListener('pageshow',function(e){if(e.persisted)document.querySelectorAll('form').forEach(function(f){var s=states.get(f);if(s)restart(s);});});
}());
