# Dependabot recommendations from GitHub

Forgejo is the source of reviewed changes and deployment. GitHub supplies dependency
recommendations; fetching its remote does not enable Dependabot or update the GitHub copy.

## Activation

1. Merge the reviewed configuration into Forgejo `main`.
2. With GitHub write permission, update **only** GitHub `main` from Forgejo `main`.
   The `.github/dependabot.yml` file must exist on GitHub's default branch. An example
   manual synchronization is `git fetch origin main`, followed by
   `git push github refs/remotes/origin/main:refs/heads/main`.
3. In GitHub repository security settings, verify the dependency graph, Dependabot
   alerts and Dependabot security updates are enabled. Version updates use the
   committed configuration and run on Monday at 06:00 Asia/Yekaterinburg.
4. Review the first Dependabot update-job logs on GitHub to confirm each configured
   ecosystem succeeds. Configuration presence alone does not establish a successful run.

An automatic mirror must preserve GitHub `dependabot/*` branches. Do not use a full
`git push --mirror` for this purpose. No automatic mirror is configured by these files.
Security settings can require administrator access; a read-only token can fetch branches
but cannot activate those settings or publish the mirror.

See GitHub's [version-update setup](https://docs.github.com/en/code-security/how-tos/secure-your-supply-chain/secure-your-dependencies/configure-version-updates)
and [security-update setup](https://docs.github.com/en/code-security/how-tos/secure-your-supply-chain/secure-your-dependencies/configure-security-updates).

## Coverage and limits

| Dependency source | Coverage |
| --- | --- |
| `composer.json` and `composer.lock` | Production, development and transitive packages; grouped PHP updates and security updates. |
| Root `compose*.yaml` files | Literal registry image tags and digests, including the test PostgreSQL image. |
| `infra/deploy/runners.compose.yaml` | Registry-backed Forgejo runner tags/digests; the nested directory is explicitly configured. |
| Dockerfile literal `FROM` tag and digest | Base image tag/digest updates are discoverable, including digest changes that refresh PHP patches within the pinned image variant. PHP minor upgrades still need a deliberate compatibility review. |
| Production and test PostgreSQL images | Literal `postgres:19.0-alpine` tags and digests are scanned. Major updates also require the [database migration procedure](postgres19.md), storage layout and Doctrine version changes. |
| Other Compose image tags containing `${VARIABLE}` | Not assumed covered; prefer literal reviewed tags and digests for registry images. |
| Forgejo `uses: https://github.com/...@SHA` | Not recognized by the GitHub Actions parser, which expects `owner/repository@ref`. Adding a `github-actions` entry alone would not fix this. |
| Docker image references inside shell scripts | Not scanned as Docker/Compose manifests. Review the tools image and shared-queue helper images separately. |
| Local images such as `forgejo-deploy-runner:local` | Built locally; no remote release stream for Dependabot to follow. |
| OS packages and PHP extensions installed during builds | Rebuild and validate separately; these are not Composer package updates. |

The parser limitations above were checked against Dependabot's primary source:
[Docker parser](https://github.com/dependabot/dependabot-core/blob/main/docker/lib/dependabot/docker/file_parser.rb),
[Compose fetcher](https://github.com/dependabot/dependabot-core/blob/main/docker/lib/dependabot/docker_compose/file_fetcher.rb),
[Compose parser](https://github.com/dependabot/dependabot-core/blob/main/docker/lib/dependabot/docker_compose/file_parser.rb)
and [GitHub Actions reference syntax](https://github.com/dependabot/dependabot-core/blob/main/github_actions/lib/dependabot/github_actions/constants.rb).
Supported ecosystems are listed in [GitHub's documentation](https://docs.github.com/en/code-security/reference/supply-chain-security/supported-ecosystems-and-repositories).

## Importing a recommendation

Fetch `github`, inspect the Dependabot branch or PR, and bring the desired change into
a Forgejo feature branch. Submit it through the required Forgejo CI and merge there.
Then synchronize GitHub `main` again. Do not merge update PRs only on GitHub, since that
would let the recommendation copy diverge from the source used for deployment.

Major PostgreSQL or PHP upgrades still need an explicit compatibility and migration
review. Dependabot recommendations never trigger the production deployment button.
