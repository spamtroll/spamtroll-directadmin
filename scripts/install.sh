#!/bin/bash
#
# Spamtroll DirectAdmin Plugin Installer
#
# This script is called by DirectAdmin when the plugin is installed.
# It sets up all necessary files and configurations for Spamtroll to work.
#
# What it does:
# 1. Installs the spamtroll-check script to /usr/local/bin/
# 2. Creates the Exim ACL configuration in /etc/exim.acl_check_message.pre.conf
# 3. Creates the post-scan verdict translation in /etc/exim.easy_spam_fighter/check_message.conf.custom.post
#    (native X-Spam-Status, applied after SpamAssassin/rspamd)
# 4. Creates the config file in plugin data directory (if not exists)
# 5. Creates the log file /var/log/spamtroll.log
# 6. Restarts Exim to apply the ACL changes
#
# Requirements:
# - jq (for JSON parsing)
# - curl (for API calls)
#

set -e

# Paths
PLUGIN_DIR="/usr/local/directadmin/plugins/spamtroll"
EXIM_ACL_FILE="/etc/exim.acl_check_message.pre.conf"
ESF_DIR="/etc/exim.easy_spam_fighter"
ESF_CHECK_MESSAGE="$ESF_DIR/check_message.conf"
EXIM_ACL_POST_FILE="$ESF_DIR/check_message.conf.custom.post"
SPAMTROLL_BIN="/usr/local/bin/spamtroll-check"
DATA_DIR="$PLUGIN_DIR/data"
CONFIG_FILE="$DATA_DIR/spamtroll.conf"
LOG_FILE="/var/log/spamtroll.log"
QUOTA_LOG_DIR="/var/log/spamtroll"

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
NC='\033[0m' # No Color

echo "=========================================="
echo "  Spamtroll DirectAdmin Plugin Installer"
echo "=========================================="
echo ""

# Check if running as root
if [[ $EUID -ne 0 ]]; then
    echo -e "${RED}Error: This script must be run as root${NC}"
    exit 1
fi

# Check for required tools
echo "Checking dependencies..."

if ! command -v curl &> /dev/null; then
    echo -e "${YELLOW}Warning: curl not found. Installing...${NC}"
    yum install -y curl 2>/dev/null || apt-get install -y curl 2>/dev/null || {
        echo -e "${RED}Error: Failed to install curl${NC}"
        exit 1
    }
fi

if ! command -v jq &> /dev/null; then
    echo -e "${YELLOW}Warning: jq not found. Installing...${NC}"
    yum install -y jq 2>/dev/null || apt-get install -y jq 2>/dev/null || {
        echo -e "${RED}Error: Failed to install jq${NC}"
        exit 1
    }
fi

echo -e "${GREEN}Dependencies OK${NC}"

# Install spamtroll-check script.
# NOTE: we deliberately use a symlink into the plugin directory rather
# than a copy. DA plugin updates rewrite $PLUGIN_DIR/exim/spamtroll-check
# in place — a copy at /usr/local/bin/ would keep running the old code
# (e.g. an old API URL), silently breaking the Exim hook for hours.
echo ""
echo "Installing spamtroll-check script..."
if [[ -f "$PLUGIN_DIR/exim/spamtroll-check" ]]; then
    chmod 755 "$PLUGIN_DIR/exim/spamtroll-check"
    ln -sf "$PLUGIN_DIR/exim/spamtroll-check" "$SPAMTROLL_BIN"
    echo -e "${GREEN}Installed: $SPAMTROLL_BIN → $PLUGIN_DIR/exim/spamtroll-check${NC}"
else
    echo -e "${RED}Error: spamtroll-check script not found in plugin directory${NC}"
    exit 1
fi

# Create data directory.
# Ownership note:
#   * The DirectAdmin plugin CGI (admin/index.html) runs as user `admin`,
#     NOT `diradmin`, so the data dir and config file must be writable
#     by `admin`.
#   * The Exim ACL check script (exim/spamtroll-check) runs under Exim
#     itself, which is the `mail` user on nawia-class setups.
#   * Pick owner:group = admin:mail so admin writes + mail reads,
#     mode 0750 on dirs and 0640 on files.
echo ""
echo "Setting up data directory..."
mkdir -p "$DATA_DIR/cache" "$DATA_DIR/whitelists"
chown -R admin:mail "$DATA_DIR"
chmod 750 "$DATA_DIR"
chmod 750 "$DATA_DIR/cache"
# Per-account whitelist files are written by the panel (running as admin)
# and read by Exim (group mail). The setgid bit makes new files inherit
# group mail so an account can save its whitelist without root help.
chmod 2750 "$DATA_DIR/whitelists"
echo -e "${GREEN}Created: $DATA_DIR${NC}"

# Create config file (if not exists)
echo ""
echo "Setting up configuration..."
if [[ ! -f "$CONFIG_FILE" ]]; then
    cat > "$CONFIG_FILE" <<'CONF'
# Spamtroll Configuration
# Edit via DirectAdmin panel or manually here
#
# ENABLED: Set to "true" to enable spam filtering
# API_KEY: Your Spamtroll API key (get from https://spamtroll.io/dashboard)
# API_URL: Spamtroll API endpoint
# LOG_LEVEL: debug, info, or error
# TIMEOUT: API timeout in seconds

ENABLED=false
API_KEY=""
API_URL="https://api.spamtroll.io/api/v1/scan/check"
LOG_LEVEL="info"
TIMEOUT=5
CONF
    chmod 640 "$CONFIG_FILE"
    chown admin:mail "$CONFIG_FILE"
    echo -e "${GREEN}Created: $CONFIG_FILE${NC}"
else
    echo -e "${YELLOW}Config file already exists, keeping current settings${NC}"
fi

# Install Exim ACL
echo ""
echo "Configuring Exim ACL..."

# Backup existing ACL if present
if [[ -f "$EXIM_ACL_FILE" ]]; then
    BACKUP_FILE="${EXIM_ACL_FILE}.backup.$(date +%Y%m%d%H%M%S)"
    cp "$EXIM_ACL_FILE" "$BACKUP_FILE"
    echo -e "${YELLOW}Backed up existing ACL to: $BACKUP_FILE${NC}"
fi

# Install new ACL
if [[ -f "$PLUGIN_DIR/exim/acl_check_message.pre.conf" ]]; then
    cp "$PLUGIN_DIR/exim/acl_check_message.pre.conf" "$EXIM_ACL_FILE"
    chmod 644 "$EXIM_ACL_FILE"
    chown root:root "$EXIM_ACL_FILE"
    echo -e "${GREEN}Installed: $EXIM_ACL_FILE${NC}"
else
    echo -e "${RED}Error: ACL config not found in plugin directory${NC}"
    exit 1
fi

# Install post-scan verdict translation (native X-Spam-Status, applied
# after SpamAssassin/rspamd — see exim/check_message.conf.custom.post).
# The Easy Spam Fighter stage pulls this file in through its documented
# *.custom.post slot, which survives `directadmin build exim_conf`;
# verify the slot exists so a future ESF layout change fails loudly
# instead of silently leaving verdicts untranslated.
if [[ ! -f "$ESF_CHECK_MESSAGE" ]] || ! grep -q 'custom\.post' "$ESF_CHECK_MESSAGE"; then
    echo -e "${RED}Error: Easy Spam Fighter has no custom.post slot — refusing to install a verdict hook Exim would never run${NC}"
    exit 1
fi
mkdir -p "$(dirname "$EXIM_ACL_POST_FILE")"
if [[ -f "$EXIM_ACL_POST_FILE" ]]; then
    BACKUP_FILE="${EXIM_ACL_POST_FILE}.backup.$(date +%Y%m%d%H%M%S)"
    cp "$EXIM_ACL_POST_FILE" "$BACKUP_FILE"
    echo -e "${YELLOW}Backed up existing post-scan ACL to: $BACKUP_FILE${NC}"
fi
if [[ -f "$PLUGIN_DIR/exim/check_message.conf.custom.post" ]]; then
    cp "$PLUGIN_DIR/exim/check_message.conf.custom.post" "$EXIM_ACL_POST_FILE"
    chmod 644 "$EXIM_ACL_POST_FILE"
    chown root:root "$EXIM_ACL_POST_FILE"
    echo -e "${GREEN}Installed: $EXIM_ACL_POST_FILE${NC}"
else
    echo -e "${RED}Error: post-scan ACL config not found in plugin directory${NC}"
    exit 1
fi

# Create log file.
# Written by both the Exim check script (user: mail) and the admin
# dashboard (user: admin). Both need write access.
echo ""
echo "Setting up log file..."
touch "$LOG_FILE"
chmod 660 "$LOG_FILE"
chown admin:mail "$LOG_FILE"
mkdir -p "$QUOTA_LOG_DIR"
chown admin:mail "$QUOTA_LOG_DIR"
chmod 750 "$QUOTA_LOG_DIR"
touch "$QUOTA_LOG_DIR/quota_skipped.log"
chown admin:mail "$QUOTA_LOG_DIR/quota_skipped.log"
chmod 660 "$QUOTA_LOG_DIR/quota_skipped.log"
echo -e "${GREEN}Created: $LOG_FILE${NC}"

# Install logrotate config
echo ""
echo "Installing logrotate configuration..."
if [[ -f "$PLUGIN_DIR/exim/spamtroll-logrotate" ]]; then
    cp "$PLUGIN_DIR/exim/spamtroll-logrotate" /etc/logrotate.d/spamtroll
    chmod 644 /etc/logrotate.d/spamtroll
    echo -e "${GREEN}Installed: /etc/logrotate.d/spamtroll${NC}"
else
    echo -e "${YELLOW}Warning: logrotate config not found in plugin directory${NC}"
fi

# Rebuild Exim configuration via DirectAdmin
echo ""
echo "Rebuilding Exim configuration..."
if [[ -x /usr/local/directadmin/directadmin ]]; then
    cd /usr/local/directadmin && ./directadmin build exim_conf 2>&1
    echo -e "${GREEN}Exim configuration rebuilt successfully${NC}"
else
    # Fallback for non-standard DA installations
    if systemctl restart exim 2>/dev/null; then
        echo -e "${GREEN}Exim restarted successfully${NC}"
    elif service exim restart 2>/dev/null; then
        echo -e "${GREEN}Exim restarted successfully${NC}"
    else
        echo -e "${YELLOW}Warning: Could not rebuild Exim config. Please run: cd /usr/local/directadmin && ./directadmin build exim_conf${NC}"
    fi
fi

# Verify installation
echo ""
echo "Verifying installation..."
ERRORS=0

if [[ ! -x "$SPAMTROLL_BIN" ]]; then
    echo -e "${RED}Error: $SPAMTROLL_BIN not executable${NC}"
    ((ERRORS++))
fi

if [[ ! -f "$CONFIG_FILE" ]]; then
    echo -e "${RED}Error: $CONFIG_FILE not found${NC}"
    ((ERRORS++))
fi

if [[ ! -f "$EXIM_ACL_FILE" ]]; then
    echo -e "${RED}Error: $EXIM_ACL_FILE not found${NC}"
    ((ERRORS++))
fi

if [[ $ERRORS -eq 0 ]]; then
    echo -e "${GREEN}All components installed correctly${NC}"
else
    echo -e "${RED}Installation completed with $ERRORS errors${NC}"
    exit 1
fi

echo ""
echo "=========================================="
echo -e "${GREEN}Installation complete!${NC}"
echo "=========================================="
echo ""
echo "Next steps:"
echo "1. Go to DirectAdmin > Control Panel > Anti-Spam > Settings"
echo "2. Enter your API key from https://spamtroll.io/dashboard"
echo "3. Enable spam filtering"
echo ""
echo "For support, visit: https://spamtroll.io/support"
echo ""

exit 0
