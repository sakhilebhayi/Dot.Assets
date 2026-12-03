"""Inline styles.css, engine.js and ui.js into one page for publishing as a claude.ai artifact.

The artifact host wraps the page in its own doctype/head/body skeleton, so the output starts
with <title> and <style> and carries no document tags of its own.

Usage: python3 build-artifact.py <output.html>
"""
import pathlib
import sys

here = pathlib.Path(__file__).parent
css = (here / 'styles.css').read_text()
js = [(here / name).read_text() for name in ('engine.js', 'ui.js')]
for code in [css, *js]:
    if '</script' in code.lower() or '</style' in code.lower():
        sys.exit('A source file contains a closing tag that would end its inline block early.')

page = f"""<title>Dot.Assets</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500&family=IBM+Plex+Sans+Condensed:wght@500;600&family=IBM+Plex+Sans:wght@400;500;600&display=swap" rel="stylesheet">
<style>
{css}
</style>
<div class="shell">
  <nav class="rail" id="rail" aria-label="Main"></nav>
  <div class="main">
    <header class="statebar" id="statebar"></header>
    <main class="page" id="view" tabindex="-1"></main>
  </div>
</div>
<script src="https://cdnjs.cloudflare.com/ajax/libs/xlsx/0.18.5/xlsx.full.min.js"></script>
<script>
{js[0]}
</script>
<script>
{js[1]}
</script>
"""
out = pathlib.Path(sys.argv[1])
out.write_text(page)
print(f'{out} — {len(page.encode()) / 1024:.0f} KB')
