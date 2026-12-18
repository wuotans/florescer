"use strict";
(() => {
  const modal=document.getElementById("installDialog");
  const result=document.getElementById("installResult");
  const help=document.getElementById("installHelp");
  const installButtons=[...document.querySelectorAll("[data-install-app]")];
  let deferredPrompt=null;
  let installed=false;
  const standalone=()=>installed||window.matchMedia("(display-mode: standalone)").matches||navigator.standalone===true;
  function refresh(){installButtons.forEach(b=>{b.hidden=standalone()});}
  window.addEventListener("beforeinstallprompt",event=>{event.preventDefault();deferredPrompt=event;refresh()});
  window.addEventListener("appinstalled",()=>{installed=true;deferredPrompt=null;refresh();if(modal.open)modal.close()});
  const display=window.matchMedia("(display-mode: standalone)");
  if(display.addEventListener)display.addEventListener("change",refresh);
  function instructions(){
    const ua=navigator.userAgent||"";
    const ios=/iPhone|iPad|iPod/.test(ua)||(navigator.platform==="MacIntel"&&navigator.maxTouchPoints>1);
    const android=/Android/.test(ua);
    const iosSteps='<h3>iPhone / iPad</h3><ol><li>Abra esta página no Safari.</li><li>Toque em Compartilhar.</li><li>Escolha Adicionar à Tela de Início.</li><li>Se aparecer, ative Abrir como App da Web e confirme.</li></ol>';
    const androidSteps='<h3>Android</h3><ol><li>Abra o Florescer no Google Chrome.</li><li>Toque no menu de três pontos.</li><li>Escolha Instalar app ou Adicionar à tela inicial e confirme.</li></ol>';
    help.innerHTML=ios?iosSteps:android?androidSteps:androidSteps+iosSteps+'<p class="muted">No computador, procure o ícone de instalação na barra de endereços do navegador, quando disponível.</p>';
  }
  async function install(){
    if(standalone())return;
    result.textContent="";
    if(deferredPrompt){
      const prompt=deferredPrompt;deferredPrompt=null;
      try{await prompt.prompt();const choice=await prompt.userChoice;if(choice.outcome==="accepted"){result.textContent="Solicitação de instalação aceita.";return}}
      catch{}
    }
    instructions();if(!modal.open)modal.showModal();
  }
  installButtons.forEach(button=>button.addEventListener("click",install));
  refresh();
  if("serviceWorker" in navigator&&window.isSecureContext){
    navigator.serviceWorker.register("./sw.js",{scope:"./",updateViaCache:"none"}).catch(()=>{ /* instalação manual por navegador continua disponível */ });
  }
})();
