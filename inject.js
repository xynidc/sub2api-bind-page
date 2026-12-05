/* Sub2API 控制台侧边栏注入「QQ 绑定」入口
 * 由 nginx sub_filter 注入到 index.html，SPA 渲染侧边栏后追加菜单项。
 * 找不到目标容器时静默退出，不影响站点本身。 */
(function () {
  if (window.top !== window.self) return; // 不在 iframe 内注入
  var ID = 's2a-qqbind-link';
  var ICON =
    '<svg class="h-5 w-5 flex-shrink-0" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true">' +
    '<path d="M3.9 12c0-1.71 1.39-3.1 3.1-3.1h4V7H7c-2.76 0-5 2.24-5 5s2.24 5 5 5h4v-1.9H7c-1.71 0-3.1-1.39-3.1-3.1zM8 13h8v-2H8v2zm9-6h-4v1.9h4c1.71 0 3.1 1.39 3.1 3.1s-1.39 3.1-3.1 3.1h-4V17h4c2.76 0 5-2.24 5-5s-2.24-5-5-5z"/></svg>';

  function inject() {
    if (document.getElementById(ID)) return true;
    var nav = document.querySelector('nav.sidebar-nav');
    if (!nav) return false;
    var sec = document.createElement('div');
    sec.className = 'sidebar-section';
    var a = document.createElement('a');
    a.id = ID;
    a.className = 'sidebar-link mb-1';
    a.href = '/bind/';
    a.title = 'QQ 绑定';
    a.innerHTML =
      ICON +
      '<span class="sidebar-label">QQ 绑定</span>';
    sec.appendChild(a);
    nav.appendChild(sec);
    return true;
  }

  var tries = 0;
  var timer = setInterval(function () {
    tries += 1;
    if (inject() || tries > 120) clearInterval(timer); // 最多探测 60 秒
  }, 500);
  if (window.MutationObserver) {
    new MutationObserver(function () { inject(); }).observe(
      document.documentElement, { childList: true, subtree: true });
  }
})();
