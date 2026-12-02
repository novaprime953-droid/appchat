const toc = document.getElementById('toc');
const search = document.getElementById('search');
const sections = [...document.querySelectorAll('main section')];

sections.forEach((section, index) => {
  const heading = section.querySelector('h1, h2');
  if (!heading) {
    return;
  }

  section.id = section.id || `section-${index}`;

  const link = document.createElement('a');
  link.href = `#${section.id}`;
  link.textContent = heading.textContent;
  toc.appendChild(link);
});

search.addEventListener('input', () => {
  const query = search.value.trim().toLowerCase();

  sections.forEach((section) => {
    const text = section.textContent.toLowerCase();
    section.style.display = text.includes(query) ? 'block' : 'none';
    section.querySelectorAll('details').forEach((detail) => {
      detail.open = query.length > 0 && detail.textContent.toLowerCase().includes(query);
    });
  });
});

toc.addEventListener('click', (event) => {
  if (!event.target.closest('a')) return;
  search.value = '';
  sections.forEach((section) => { section.style.display = ''; });
});
