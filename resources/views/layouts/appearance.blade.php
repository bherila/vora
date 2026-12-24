{{--
    Theme setup shared by every page that has its own <head>. vora ships its own
    light and dark themes, so browsers must not recolor it:
    - color-scheme tells Safari's Adaptive Dark Mode, and other browsers that
      darken pages, that both themes are supported.
    - darkreader-lock turns the Dark Reader extension off on this site.
    Keep both in the HTML rather than adding them from JavaScript, and keep them
    ahead of the stylesheets. The script picks the theme before first paint.
--}}
<meta name="color-scheme" content="light dark">
<meta name="darkreader-lock">
<script @cspNonce>
  (function() {
    try {
      var theme = localStorage.getItem('theme') || 'system';
      var d = document.documentElement;
      var isDark = theme === 'dark' || (theme === 'system' && window.matchMedia('(prefers-color-scheme: dark)').matches);
      if (isDark) d.classList.add('dark'); else d.classList.remove('dark');
    } catch (e) { /* no-op */ }
  })();
</script>
