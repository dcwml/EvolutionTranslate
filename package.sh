#!/usr/bin/env bash
# EvolutionTranslate test-build packager.
#
# 产出：<仓库同级>/evot-dist/evolution-translate-<版本号>.<日期时间>.zip
#   版本号规则：保持 EVOT_VERSION 基线（如 1.5.3），追加时间戳 → `1.5.3.20261217.1852`。
#   （点分段时间戳对 WP version_compare 恒为"大于"基线，GitHub Updater 不会把测试包当旧版催更。）
#
# 不影响 git 仓库：全部改动发生在系统临时目录的副本上，仓库文件零修改、零还原动作。
# 用法：bash package.sh   （在仓库任意位置可执行，自动定位仓库根）
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
BASE_VER="$(grep -oP "define\( 'EVOT_VERSION', '\K[^']+" "$REPO_ROOT/evolution-translate.php")"
STAMP="$(date +%Y%m%d.%H%M)"
TEST_VER="${BASE_VER}.${STAMP}"

STAGE="$(mktemp -d "${TMPDIR:-/tmp}/evot-pkg-${TEST_VER}.XXXXXX")"
DIST_DIR="$(dirname "$REPO_ROOT")/evot-dist"
ZIP_PATH="$DIST_DIR/evolution-translate-$TEST_VER.zip"

cleanup() { rm -rf "$STAGE"; }
trap cleanup EXIT

# 1) 只拷贝生产所需文件到临时副本（不含 .git/tests/CI/文档）。
PLUGIN_DIR="$STAGE/evolution-translate"
mkdir -p "$PLUGIN_DIR"
cp "$REPO_ROOT/evolution-translate.php" "$REPO_ROOT/uninstall.php" "$REPO_ROOT/readme.txt" "$REPO_ROOT/LICENSE" "$PLUGIN_DIR/"
cp -r "$REPO_ROOT/includes" "$PLUGIN_DIR/includes"
rm -f "$PLUGIN_DIR/includes/.DS_Store"

# 2) 仅在副本上改版本号：插件头 Version + EVOT_VERSION 常量。
sed -i.bak \
	-e "s/^ \* Version:           ${BASE_VER}\$/ * Version:           ${TEST_VER}/" \
	-e "s/define( 'EVOT_VERSION', '${BASE_VER}' )/define( 'EVOT_VERSION', '${TEST_VER}' )/" \
	"$PLUGIN_DIR/evolution-translate.php"
rm -f "$PLUGIN_DIR/evolution-translate.php.bak"

# 防御：两处都必须改到，否则说明格式漂移，立即失败而不是打出错版本包。
grep -q "Version:           ${TEST_VER}" "$PLUGIN_DIR/evolution-translate.php" || { echo "FATAL: header Version replace failed" >&2; exit 1; }
grep -q "define( 'EVOT_VERSION', '${TEST_VER}' )" "$PLUGIN_DIR/evolution-translate.php" || { echo "FATAL: EVOT_VERSION define replace failed" >&2; exit 1; }

# 3) 打 zip（顶层目录必须是 evolution-translate/，符合 WP 插件包约定）。
#    注意：PowerShell Compress-Archive 产出的 zip 路径分隔符是反斜杠（不合规范，
#    服务器 unzip 会警告），所以优先 zip / python3 zipfile，不使用 Compress-Archive。
mkdir -p "$DIST_DIR"
rm -f "$ZIP_PATH"
if command -v zip >/dev/null 2>&1; then
	( cd "$STAGE" && zip -qr "$ZIP_PATH" evolution-translate )
elif command -v python3 >/dev/null 2>&1; then
	python3 - "$STAGE/evolution-translate" "$ZIP_PATH" <<'PYEOF'
import os, sys, zipfile
src, dst = sys.argv[1], sys.argv[2]
with zipfile.ZipFile(dst, "w", zipfile.ZIP_DEFLATED) as zf:
	for root, _dirs, files in os.walk(src):
		for fn in files:
			full = os.path.join(root, fn)
			arc = "evolution-translate/" + os.path.relpath(full, src).replace(os.sep, "/")
			zf.write(full, arc)
PYEOF
else
	echo "FATAL: need zip or python3 to build a spec-compliant plugin zip" >&2
	exit 1
fi

echo "BASE_VER : $BASE_VER"
echo "TEST_VER : $TEST_VER"
echo "ZIP      : $ZIP_PATH"
if command -v sha256sum >/dev/null 2>&1; then
	sha256sum "$ZIP_PATH"
fi
echo "git 状态未受影响（仓库零修改）；安装后插件列表将显示 $TEST_VER。"
