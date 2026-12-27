// Inlined at the top of every page's <head>, ahead of the stylesheets, so the
// page is painted in the visitor's colour scheme from the start. It makes the
// same choice Application#initColorScheme makes once the app has booted.
// Not bundled: keep it plain ES5 with no dependencies.
function applyColorScheme(forumScheme, usersCanChoose, disabledSchemes) {
  var html = document.documentElement;

  // The server has rendered the user's own scheme, or the forum's default.
  var scheme = html.getAttribute('data-theme') || forumScheme;

  // A guest's choice is kept for the tab only, where the server can't see it.
  if (usersCanChoose && html.classList.contains('guest-user')) {
    try {
      var chosen = sessionStorage.getItem('colorScheme');

      if (chosen && disabledSchemes.indexOf(chosen) === -1) scheme = chosen;
    } catch (e) {
      // The browser blocks storage.
    }
  }

  if (scheme === 'auto') {
    scheme = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';

    if (window.matchMedia('(prefers-contrast: more)').matches && disabledSchemes.indexOf(scheme + '-hc') === -1) {
      scheme += '-hc';
    }
  }

  html.setAttribute('data-theme', scheme);
}
