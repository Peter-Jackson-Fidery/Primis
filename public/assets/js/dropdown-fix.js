/* Row action menus inside scrollable tables used to be clipped by the table container (worst with 1-2 rows after searching).
   Before a dropdown opens, give it Popper's "fixed" strategy so the menu is positioned against the viewport and is never cut off. */
(function(){
  document.addEventListener('show.bs.dropdown',function(e){
    var trigger=e.target;
    if(!trigger||!trigger.closest||!trigger.closest('.table-responsive, table')||!window.bootstrap)return;
    var inst=bootstrap.Dropdown.getInstance(trigger);
    if(inst&&inst._config&&typeof inst._config.popperConfig!=='function'){
      inst._config.popperConfig=function(def){var c=def||{};c.strategy='fixed';return c;};
    }
    var m=trigger.parentElement&&trigger.parentElement.querySelector('.dropdown-menu');
    if(m)m.style.zIndex='2000';
  });
})();
