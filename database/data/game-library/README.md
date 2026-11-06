# 游戏资料包

这里的每个 `.json` / `.json.gz` 文件都是一份游戏资料包（`games:import` 的格式：`providers`、`games`，图片可以是 data URI 或 `library/...` 的 OSS 路径）。

- 一键安装时，`database/data/game-library.json.gz` 和这里的所有资料包都会导入游戏库。
- `sitectl update` 时，新增或改过的资料包只补导入游戏库里还没有的游戏和厂商，后台改过、删过的游戏不受影响。每个资料包的同一版本只导入一次。
- 生成资料包：在已导入资料的服务器上执行 `php artisan games:export database/data/game-library/名称.json.gz`（图片转成 WebP 嵌入文件）；所有服务器共用同一个 OSS 时可加 `--paths`，只保存图片路径，文件小很多。
- 单个文件不能超过 GitHub 的 100 MB 上限，太大时按厂商分成多个文件。
