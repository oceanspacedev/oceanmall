#!/bin/sh
# The Sentry CLI for the release build's source map upload (cli.executable in sentry.properties): a failed
# upload only warns, as on iOS and the web, since the app works the same without it.
SENTRY_ALLOW_FAILURE=true exec node "$(node --print "require.resolve('@sentry/cli/bin/sentry-cli')")" "$@"
