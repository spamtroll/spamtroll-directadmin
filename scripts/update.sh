#!/bin/bash
#
# Spamtroll DirectAdmin Plugin Update Script
#
# This script is called by DirectAdmin when the plugin is updated.
# It updates the check script and ACL while preserving user configuration.
#

set -e
set -o pipefail

# DirectAdmin shows the plugin's update output only when something goes
# wrong, and `set -e` exits silently. Without this trap a failure looked
# to the admin exactly like a successful update.
trap 'echo "Spamtroll update FAILED at line $LINENO (exit $?). The plugin on disk may be newer than the installed ACL; re-run scripts/update.sh." >&2' ERR

# Paths
PLUGIN_DIR="/usr/local/directadmin/plugins/spamtroll"
EXIM_ACL_FILE="/etc/exim.acl_check_message.pre.conf"
ESF_DIR="/etc/exim.easy_spam_fighter"
ESF_CHECK_MESSAGE="$ESF_DIR/check_message.conf"
EXIM_ACL_POST_FILE="$ESF_DIR/check_message.conf.custom.post"
SPAMTROLL_BIN="/usr/local/bin/spamtroll-check"
LOG_FILE="/var/log/spamtroll.log"
QUOTA_LOG_DIR="/var/log/spamtroll"

# Colors for output
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
NC='\033[0m' # No Color

echo "=========================================="
echo "  Spamtroll DirectAdmin Plugin Updater"
echo "=========================================="
echo ""

# Check if running as root
if [[ $EUID -ne 0 ]]; then
    echo "Error: This script must be run as root"
    exit 1
fi

# Update spamtroll-check script.
#
# install.sh deliberately symlinks $SPAMTROLL_BIN at the copy inside the
# plugin directory, so that an update to the plugin takes effect without
# a second copy step. `cp` follows that symlink and therefore copied the
# file onto itself — GNU cp refuses with "are the same file" and exits 1,
# and `set -e` killed the script right here, before the ACL, logrotate
# and Exim rebuild below. Every update since was a no-op on the ACL.
# Re-link instead, matching install.sh.
echo "Updating spamtroll-check script..."
if [[ -f "$PLUGIN_DIR/exim/spamtroll-check" ]]; then
    chmod 755 "$PLUGIN_DIR/exim/spamtroll-check"
    ln -sfn "$PLUGIN_DIR/exim/spamtroll-check" "$SPAMTROLL_BIN"
    echo -e "${GREEN}Updated: $SPAMTROLL_BIN -> $PLUGIN_DIR/exim/spamtroll-check${NC}"
else
    echo -e "${YELLOW}Warning: Source file not found, skipping${NC}"
fi

# Update Exim ACL
echo ""
echo "Updating Exim ACL configuration..."
if [[ -f "$PLUGIN_DIR/exim/acl_check_message.pre.conf" ]]; then
    # Backup existing ACL
    if [[ -f "$EXIM_ACL_FILE" ]]; then
        BACKUP_FILE="${EXIM_ACL_FILE}.backup.$(date +%Y%m%d%H%M%S)"
        cp "$EXIM_ACL_FILE" "$BACKUP_FILE"
        echo -e "${YELLOW}Backed up existing ACL to: $BACKUP_FILE${NC}"
    fi
    cp "$PLUGIN_DIR/exim/acl_check_message.pre.conf" "$EXIM_ACL_FILE"
    chmod 644 "$EXIM_ACL_FILE"
    chown root:root "$EXIM_ACL_FILE"
    echo -e "${GREEN}Updated: $EXIM_ACL_FILE${NC}"
else
    echo -e "${YELLOW}Warning: Source file not found, skipping${NC}"
fi

# Update post-scan verdict translation (native X-Spam-Status).
echo ""
echo "Updating post-scan verdict translation..."
if [[ -f "$PLUGIN_DIR/exim/check_message.conf.custom.post" ]]; then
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
    cp "$PLUGIN_DIR/exim/check_message.conf.custom.post" "$EXIM_ACL_POST_FILE"
    chmod 644 "$EXIM_ACL_POST_FILE"
    chown root:root "$EXIM_ACL_POST_FILE"
    echo -e "${GREEN}Updated: $EXIM_ACL_POST_FILE${NC}"
else
    echo -e "${YELLOW}Warning: Source file not found, skipping${NC}"
fi

# Ensure the per-account whitelist directory exists and stays readable by
# Exim (mail group) while the panel (admin user) writes its files.
echo ""
echo "Repairing per-account whitelist directory..."
mkdir -p "$PLUGIN_DIR/data/whitelists"
chown admin:mail "$PLUGIN_DIR/data/whitelists"
chmod 2750 "$PLUGIN_DIR/data/whitelists"
find "$PLUGIN_DIR/data/whitelists" -maxdepth 1 -type f -name '*.conf' -exec chown admin:mail {} + -exec chmod 640 {} +
echo -e "${GREEN}Updated: $PLUGIN_DIR/data/whitelists${NC}"

# Repair logs left unwritable by older logrotate configurations. Exim
# runs as mail and the panel as admin; preserve all existing contents.
echo ""
echo "Repairing Spamtroll log permissions..."
touch "$LOG_FILE"
chown admin:mail "$LOG_FILE"
chmod 660 "$LOG_FILE"
mkdir -p "$QUOTA_LOG_DIR"
chown admin:mail "$QUOTA_LOG_DIR"
chmod 750 "$QUOTA_LOG_DIR"
touch "$QUOTA_LOG_DIR/quota_skipped.log"
chown admin:mail "$QUOTA_LOG_DIR/quota_skipped.log"
chmod 660 "$QUOTA_LOG_DIR/quota_skipped.log"

# Update logrotate config
echo ""
echo "Updating logrotate configuration..."
if [[ -f "$PLUGIN_DIR/exim/spamtroll-logrotate" ]]; then
    cp "$PLUGIN_DIR/exim/spamtroll-logrotate" /etc/logrotate.d/spamtroll
    chmod 644 /etc/logrotate.d/spamtroll
    echo -e "${GREEN}Updated: /etc/logrotate.d/spamtroll${NC}"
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

echo ""
echo -e "${GREEN}Update complete!${NC}"
echo ""
echo "Your configuration has been preserved."
echo ""

exit 0
