<script>
  document.addEventListener('click', (e) => {
    const row = e.target.closest('tr[data-href]');
    if (row && !e.target.closest('a, button, form')) window.location = row.dataset.href;
  });
</script>
