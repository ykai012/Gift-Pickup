# GitHub 发布指南

只上传 `gift-pickup/` 的内容，不要上传它的上级原始工作目录。建议先创建私有仓库，完成人工复核后再决定是否公开；本次整理没有创建远程仓库或执行推送。

## 推荐：GitHub Desktop

1. 安装 GitHub Desktop，选择 **File → New repository**，名称填写 `gift-pickup`；Local path 选择本目录的父目录，确认最终仓库路径正好是现有 `gift-pickup/`，不要再嵌套一层。
2. 不创建新的 README、忽略模板或许可证，保留目录中的现有文件。若提示目录已存在而无法新建，可使用下方命令行先 `git init`，再选择 **Add local repository**。
3. 在 Changes 中逐个复核将提交的文件。只能看到源码、锁文件、示例配置和文档；不能有真实 `.env`、密钥、工厂制卡文件、顾客资料、SQL、日志、依赖或构建产物。
4. 创建本地提交，再点 **Publish repository**，核对账户、仓库名称及 **Keep this code private**。该操作才会实际上传。

## 可选：命令行

安装 Git 后，在 `gift-pickup/` 打开终端。以下为手动操作指引，不表示整理时已执行：

```sh
git init -b main
git status --short --untracked-files=all
git add .
git diff --cached --stat
git diff --cached
```

确认暂存文件无敏感内容后，按需配置 Git 用户名和邮箱，再提交：

```sh
git commit -m "Initial gift pickup source release"
```

在 GitHub 网页创建空仓库，不勾选自动添加 README、`.gitignore` 或许可证。把下面占位地址替换为自己的仓库地址后执行：

```sh
git remote add origin https://github.com/YOUR_ACCOUNT/gift-pickup.git
git push -u origin main
```

使用 Git Credential Manager、浏览器登录或其他受支持认证方式，不要把 GitHub 令牌写入 remote URL、脚本或提交记录。未选择许可证前不要自行添加开源许可证。

## 上传前检查

- `.gitignore` 不能保护手工网页上传，也不能自动移除已提交文件；不要把整个文件夹直接拖到网页上传。
- 不要强制添加被忽略的文件。新的 `.txt` 清单、截图、Office 文件也可能包含卡密或个人信息，忽略规则不能识别所有敏感内容。
- `.env.example` 和 `.env.trial.example` 只能放空值或示例，不能用实际 `.env` 覆盖。
- 检查 `git status --short`、`git ls-files` 及 GitHub 首次提交内容；仓库公开前再次人工复核。
- 如果密钥曾被提交，即使删除文件也仍可能留在历史；应立即轮换/撤销相应凭据，再处理仓库历史。
- 源码发布后仍须完成生产部署与验收；不应把 GitHub 仓库地址当成营业系统入口。
