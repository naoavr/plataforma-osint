#!/usr/bin/env bash
# =============================================================================
#  IDD Recon — gera o ZIP e as notas de uma release.
#
#  Uso:  bash .github/scripts/build-release.sh [pasta-de-saída]
#  Cria: <saída>/iddrecon-vX.Y.Z.zip   (pasta iddrecon/ lá dentro, igual aos ZIPs manuais)
#        <saída>/notes.md              (secção da versão em "## Alterações" do README)
#  Escreve "version=X.Y.Z" em $GITHUB_OUTPUT quando corre no GitHub Actions.
#
#  Ficam de fora: .git, .github, .gitignore, a base de dados e as sessões (data/*,
#  mantém-se data/.keep) e caches do Python.
# =============================================================================
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
OUT="${1:-$ROOT/dist}"
VERSION="$(tr -d '[:space:]' < "$ROOT/VERSION")"
[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "VERSION inválido: '$VERSION'"; exit 1; }

mkdir -p "$OUT"
OUT="$(cd "$OUT" && pwd)"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT

# cópia limpa a partir do git (só ficheiros versionados)
mkdir -p "$STAGE/iddrecon"
git -C "$ROOT" archive --format=tar HEAD | tar -x -C "$STAGE/iddrecon"
rm -rf "$STAGE/iddrecon/.github" "$STAGE/iddrecon/.gitignore"
find "$STAGE/iddrecon/data" -mindepth 1 ! -name '.keep' -exec rm -rf {} + 2>/dev/null || true
mkdir -p "$STAGE/iddrecon/data" && touch "$STAGE/iddrecon/data/.keep"
find "$STAGE/iddrecon" -name '__pycache__' -type d -prune -exec rm -rf {} +
chmod +x "$STAGE/iddrecon/install/install.sh"

ZIP="$OUT/iddrecon-v$VERSION.zip"
rm -f "$ZIP"
(cd "$STAGE" && zip -rq -X "$ZIP" iddrecon)

# notas: item "- **X.Y.Z** — …" da secção "## Alterações" até ao item seguinte
awk -v ver="$VERSION" '
    /^## /                     { insec = ($0 ~ /^## Altera/); if (grab) exit; next }
    insec && /^- \*\*/         { if (grab) exit; if (index($0, "**" ver "**")) { grab = 1; sub(/^- /, ""); print; next } }
    grab                       { sub(/^  /, ""); print }
' "$ROOT/README.md" | sed -e :a -e '/^\n*$/{$d;N;ba' -e '}' > "$OUT/notes.md"
if [[ ! -s "$OUT/notes.md" ]]; then
    echo "Aviso: não encontrei a versão $VERSION em «## Alterações» do README; notas genéricas."
    echo "IDD Recon v$VERSION" > "$OUT/notes.md"
fi
{
    echo
    echo "**Instalar / atualizar** (Debian 12): extrair o ZIP e correr \`sudo bash install/install.sh --domain … --admin …\`. Numa atualização, a pasta \`data/\` é mantida."
} >> "$OUT/notes.md"

echo "ZIP:   $ZIP ($(unzip -l "$ZIP" | tail -1 | awk '{print $2}') ficheiros, $(du -h "$ZIP" | cut -f1))"
echo "Notas: $OUT/notes.md"
[[ -n "${GITHUB_OUTPUT:-}" ]] && echo "version=$VERSION" >> "$GITHUB_OUTPUT"
exit 0
