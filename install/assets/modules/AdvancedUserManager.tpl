/**
 * AdvancedUserManager
 *
 * Manage web users in bulk: filters by date, last login, group and email domain, group changes, CSV and PDF export, spam cleaning with backup
 *
 * @category    module
 * @version     1.0.0
 * @author      Nicola Lambathakis
 * @license     http://www.gnu.org/copyleft/gpl.html GNU Public License (GPL)
 * @icon        fa fa-users
 * @internal    @shareparams 0
 * @internal    @installset base
 * @internal    @modx_category Admin
 * @internal    @properties &extended_tables=Extra user tables, comma separated (WebLoginPE);string;web_user_attributes_extended &backup_dir=Backup folder (relative to site root or absolute path);string;assets/backup/advancedusermanager/
 * @documentation Requirements: Evolution CMS 1.4, 3.1 or 3.5, PHP 7.4 or later, MySQL or MariaDB
 * @reportissues https://github.com/Nicola1971/AdvancedUserManager/issues
 * @lastupdate  27/12/2026
 */
return require MODX_BASE_PATH . 'assets/modules/advancedusermanager/advancedusermanager.module.php';
