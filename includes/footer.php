    </main>
  </div>
</div>

<script>
(() => {
  const key = 'omukambisi-theme';
  const button = document.getElementById('themeToggle');
  function setTheme(theme) {
    document.documentElement.dataset.theme = theme;
    localStorage.setItem(key, theme);
    if (button) {
      button.innerHTML = theme === 'dark' ? '<i class="bi bi-sun"></i>' : '<i class="bi bi-moon-stars"></i>';
      button.title = theme === 'dark' ? 'Switch to light mode' : 'Switch to dark mode';
    }
  }
  setTheme(localStorage.getItem(key) || 'light');
  if (button) button.addEventListener('click', () => setTheme(document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark'));
})();
</script>

</body>
</html>
