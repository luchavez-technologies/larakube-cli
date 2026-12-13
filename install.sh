#!/bin/bash

# LaraKube One-Step Standalone Installer
# "Kubernetes for Laravel from Development to Deployment"
#
# This file is the source of truth. docs.larakube.app/install.sh redirects to the copy
# on this repo's main branch, so a change here goes live when develop merges to main.

set -e

# Channel: stable (default) or canary — the tip of develop, republished under a
# single "canary" release tag on every push. Set either way:
#   curl -fsSL https://docs.larakube.app/install.sh | bash -s -- --canary
#   curl -fsSL https://docs.larakube.app/install.sh | LARAKUBE_CHANNEL=canary bash
CHANNEL="${LARAKUBE_CHANNEL:-stable}"
for arg in "$@"; do
    case "$arg" in
        --canary) CHANNEL="canary" ;;
        --stable) CHANNEL="stable" ;;
        *) echo "❌ Error: unknown option '$arg' (expected --canary or --stable)"; exit 1 ;;
    esac
done

if [ "$CHANNEL" == "canary" ]; then
    echo "🚀 LaraKube Installer starting (canary channel)..."
    echo "⚠️  Canary is the tip of develop and may be broken. Use --stable for releases."
    echo "   It installs as 'larakube', replacing any stable build already on this machine."
else
    echo "🚀 LaraKube Installer starting..."
fi

# 1. Detect OS and Architecture
OS=$(uname -s | tr '[:upper:]' '[:lower:]')
ARCH=$(uname -m)

if [ "$OS" == "darwin" ]; then
    OS="mac"
    if [ "$ARCH" == "x86_64" ]; then
        ARCH="x64"
    elif [ "$ARCH" == "arm64" ]; then
        ARCH="arm"
    else
        echo "❌ Error: Unsupported architecture: $ARCH"
        exit 1
    fi
elif [ "$OS" == "linux" ]; then
    if [ "$ARCH" == "x86_64" ]; then
        ARCH="x64"
    elif [ "$ARCH" == "aarch64" ] || [ "$ARCH" == "arm64" ]; then
        ARCH="arm"
    else
        echo "❌ Error: Unsupported architecture: $ARCH"
        exit 1
    fi
else
    echo "❌ Error: Unsupported operating system: $OS"
    exit 1
fi

# 2. Check for Existing Installation
if command -v larakube &> /dev/null; then
    echo "📦 LaraKube is already installed at $(which larakube). Updating to the latest version..."
fi

BINARY_NAME="larakube-$OS-$ARCH"
REPO="https://github.com/luchavez-technologies/larakube-cli/releases"
if [ "$CHANNEL" == "canary" ]; then
    RELEASE_URL="$REPO/download/canary/$BINARY_NAME"
else
    RELEASE_URL="$REPO/latest/download/$BINARY_NAME"
fi

# 3. Download LaraKube Standalone CLI
echo "📦 Downloading standalone LaraKube CLI for $OS ($ARCH)..."
# A fixed /tmp path lets any other local user pre-create a symlink there and
# have the `sudo mv` below follow it. mktemp picks an unpredictable name in a
# directory only this user can traverse.
TMP_DIR=$(mktemp -d)
trap 'rm -rf "$TMP_DIR"' EXIT
TMP_BINARY="$TMP_DIR/larakube"
HTTP_STATUS=$(curl -sL -w "%{http_code}" -o "$TMP_BINARY" "$RELEASE_URL")

if [ "$HTTP_STATUS" -ne 200 ]; then
    echo "❌ Error: Download failed with status $HTTP_STATUS"
    echo "URL: $RELEASE_URL"
    exit 1
fi

# 4. Global Installation
echo "🚚 Installing LaraKube to /usr/local/bin/larakube (requires sudo)..."
# A Mac with no Homebrew, or Homebrew under /opt/homebrew, has no
# /usr/local/bin at all. `install` writes to a temp name in the destination
# first, so a missing directory surfaces as ENOENT on a random filename
# ("/usr/local/bin/INS@uTpZsZ: No such file or directory") rather than as
# anything that names the real cause.
sudo mkdir -p /usr/local/bin
sudo install -m 0755 "$TMP_BINARY" /usr/local/bin/larakube

# 5. Global Configuration Initialization
echo "⚙️ Initializing global configuration..."
mkdir -p ~/.larakube
if [ ! -f ~/.larakube/config.json ]; then
    echo '{"email": "email@example.com"}' > ~/.larakube/config.json
fi

echo ""
echo "✅ LaraKube installed successfully!"
echo "--------------------------------------------------------"
echo "  ██╗      █████╗ ██████╗  █████╗ ██╗  ██╗██╗   ██╗██████╗ ███████╗"
echo "  ██║     ██╔══██╗██╔══██╗██╔══██╗██║ ██╔╝██║   ██║██╔══██╗██╔════╝"
echo "  ██║     ███████║██████╔╝███████║█████╔╝ ██║   ██║██████╔╝█████╗  "
echo "  ██║     ██╔══██║██╔══██╗██╔══██║██╔═██╗ ██║   ██║██╔══██╗██╔══╝  "
echo "  ███████╗██║  ██║██║  ██║██║  ██║██║  ██╗╚██████╔╝██████╔╝███████╗"
echo "  ╚══════╝╚═╝  ╚═╝╚═╝  ╚═╝╚═╝  ╚═╝╚═╝  ╚═╝ ╚═════╝ ╚═════╝ ╚══════╝"
echo "--------------------------------------------------------"
echo "Next steps:"
echo ""
echo "  1. Verify the install:  larakube --version"
echo "  2. Set up this machine: larakube setup"
echo ""
echo "     setup asks what this machine is for:"
echo ""
echo "       Cluster Tools and remote clusters — self-host chat, a wiki, single"
echo "       sign-on and more on a server you own. Installs kubectl and OpenTofu."
echo "       No container runtime needed."
echo ""
echo "       Local development — build and run your own apps on this machine."
echo "       Needs Docker, OrbStack or Podman with Kubernetes."
echo ""
echo "  3. Then, depending on which you chose:"
echo ""
echo "       larakube cloud:create production   # provision a server"
echo "       larakube sso:init production       # install a Cluster Tool"
echo "       larakube new my-app                # or scaffold an app"
echo ""
