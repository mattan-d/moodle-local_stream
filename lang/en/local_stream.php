<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * local_stream lang:en
 *
 * @package    local_stream
 * @copyright  2024 mattandor <mattan@centricapp.co.il>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

$string['above'] = 'Above';
$string['accountid'] = 'Account ID';
$string['adddate'] = 'Add date';
$string['addrecordingtype'] = 'Add recording type';
$string['addrecordingtype_desc'] = 'When enabled, the recording type will appear in the activity name.';
$string['areyousure'] = 'Are you sure?';
$string['audio_quality'] = 'Audio quality';
$string['basedgrouping'] = 'Recording Grouping';
$string['basedgrouping_desc'] = 'When enabled, grouping within the course will be limited to only one type of recording.';
$string['below'] = 'Below';
$string['browselist'] = 'Browse list of recordings';
$string['clientid'] = 'Client ID';
$string['clientsecret'] = 'Client secret';
$string['zoomfrommodzoom'] = 'Zoom credentials';
$string['zoomfrommodzoom_desc'] = 'The account ID, client ID and client secret are taken from the Zoom plugin settings. There is no need to enter them again.';
$string['zoomconnectionok'] = 'Connection is OK';
$string['zoommissingscopes'] = 'Missing scope: {$a}';
$string['zoomconnectionfailed'] = 'Connection failed: {$a}';
$string['zoomconnectionnoconfig'] = 'Zoom connection details are missing';
$string['course'] = 'Course name';
$string['coursedashboard'] = 'My recordings';
$string['dashboard'] = 'Meeting dashboard';
$string['daystocleanup'] = 'Cleanup older than';
$string['daystocleanup_desc'] = 'Attention: enabling this feature is the sole responsibility of the customer.';
$string['daystolisting'] = 'Days to listing';
$string['deleterecordings'] = 'Delete recordings';
$string['department'] = 'Department';
$string['downloadrecordings'] = 'Upload recordings';
$string['duration'] = 'Duration';
$string['email'] = 'Email';
$string['embeddedrecordings'] = 'Embedded recordings';
$string['embedincourse'] = 'Embed in course';
$string['embeddingsettings'] = 'Embedding';
$string['embeddingsettings_desc'] = 'Teachers can set a different value for these embedding options under User preferences → Stream preferences. A recording uses the host\'s preference when one is saved, and this site setting otherwise.';
$string['streampreferences'] = 'Stream preferences';
$string['embedpreferences'] = 'Embedding preferences';
$string['embedpreferences_desc'] = 'These options apply only to recordings owned by your email address. Leave an option on the site default, or choose your own value. The change applies to recordings embedded after you save.';
$string['embedpref_usedefault'] = 'Use site default ({$a})';
$string['embedpref_customprefix'] = 'My own prefix';
$string['resetembedpreferences'] = 'Reset teacher preferences';
$string['resetembedpreferences_desc'] = 'Removes embedding choices saved by teachers. Afterwards everyone follows the site settings on this page. <a href="{$a}">Reset all teacher embedding preferences</a>';
$string['resetembedpreferences_confirm'] = 'Reset embedding preferences for {$a} users? The site settings on this page stay as they are.';
$string['resetembedpreferences_confirm_one'] = 'Reset embedding preferences for one user? The site settings on this page stay as they are.';
$string['resetembedpreferences_done'] = 'Embedding preferences were reset for {$a} users.';
$string['resetembedpreferences_none'] = 'No teacher embedding preferences are saved. Everyone is already using the site settings.';
$string['prefix_help'] = 'This prefix will appear at the beginning of the recording name in the course.';
$string['order_help'] = 'Embedding of the recording above/below the original meeting.';
$string['addrecordingtype_help'] = 'When enabled, the recording type will appear in the activity name.';
$string['basedgrouping_help'] = 'When enabled, grouping within the course will be limited to only one type of recording.';
$string['defaultcollectionmode_help'] = 'When enabled, the first mod_stream instance created in a course will have collection mode set, allowing multiple videos to be grouped together.';
$string['endtime'] = 'End time';
$string['error'] = 'An error occurred in the system, please report it to the administrator.';
$string['errordownload'] = 'Unable to retrieve recording #{$a}.';
$string['externalip'] = 'Server URL';
$string['externalpass'] = 'Password';
$string['externaluser'] = 'User';
$string['extrafields'] = 'Extra fields';
$string['file_extension'] = 'File extension';
$string['file_size'] = 'File size';
$string['filters'] = 'Filters';
$string['has_screen_share'] = 'Has screen share';
$string['hidetopic'] = 'Hide topic';
$string['host'] = 'Host';
$string['indexrecordings'] = 'Index recordings';
$string['invalid'] = 'Invalid';
$string['meeting'] = 'Meeting';
$string['meetingid'] = 'Meeting ID';
$string['messagenewvideocontent'] =
        'We are pleased to inform you that your new recording, with the subject <b>{$a->topic}</b>, dated <u>{$a->date}</u> at <u>{$a->time}</u>, is now available for viewing on the recordings board. {$a->videolink}';
$string['messagenewvideosubject'] = 'New recording: {$a}';
$string['viewvideo'] = 'View video';
$string['messageprovider:uploaded'] = 'Notification for new video';
$string['nodownload'] = 'No download';
$string['order_desc'] = 'Embedding of the recording above/below the original meeting.';
$string['participants'] = 'Participants';
$string['participantsviews'] = 'Participants/views';
$string['platform'] = 'Platform';
$string['platform_desc'] = 'Choose the meetings platform.';
$string['platform_settings'] = 'Platform settings';
$string['pluginname'] = 'Stream';
$string['prefix'] = 'Prefix';
$string['prefix_desc'] = 'This prefix will appear at the beginning of the recording name in the course.';
$string['privacy:metadata:local_stream_rec'] = 'Personal data from meetings table.';
$string['privacy:metadata:local_stream_rec:email'] = 'User email data from meetings table.';
$string['privacy:metadata:stream'] =
        'In order to integrate with a remote Stream service, user data needs to be exchanged with that service';
$string['privacy:metadata:stream:email'] = 'The email is sent from Moodle to allow you to access your data on stream server.';
$string['privacy:metadata:stream:fullname'] = 'Your full name is sent to the remote system to allow a better user experience';
$string['progress'] = 'In progress';
$string['recording'] = 'Recording';
$string['recording_type'] = 'Recording type';
$string['recordingcycle'] = 'The recording #{$a} has been successfully completed.';
$string['recordingdeleted'] = 'The recording #{$a} has been deleted.';
$string['recordings'] = 'Recordings';
$string['recordinglocked'] = 'Locked';
$string['recordingshidden'] = 'The recording #{$a} has been hidden.';
$string['recordingshow'] = 'The recording #{$a} has been shown.';
$string['recordingsperpage'] = 'Recordings per page';
$string['recoverselected'] = 'Restore selected';
$string['confirmrecoverbulk'] = 'Restore the selected recordings? The restore runs in the background via cron and this page returns immediately. On Zoom, a file that was deleted and is still in the trash is restored from there. The result is saved in each recording log.';
$string['recoverselectednone'] = 'Select at least one recording.';
$string['recoverbulkqueued'] = '{$a} recordings were queued. Cron will restore them in the background, and the result is saved in each recording log.';
$string['refreshtoken'] = 'Refresh token';
$string['secrettoken'] = 'Secret token';
$string['settingspage'] = 'Settings';
$string['starttime'] = 'Start time';
$string['status'] = 'Status';
$string['statusqueue'] = 'Queued';
$string['statusprocess'] = 'Uploading';
$string['statusready'] = 'Ready';
$string['statusdeleted'] = 'Deleted';
$string['statusinvalid'] = 'Failed';
$string['statusarchive'] = 'Archived';
$string['storage'] = 'Storage';
$string['uploadonlywithcourse'] = 'Upload to Stream only recordings meant for a course';
$string['uploadonlywithcourse_desc'] =
        'If enabled: only recordings already linked to a course on this site are uploaded to Stream '
        . '(for example a Zoom meeting from a course). '
        . 'Recordings without a course are not uploaded — this saves space and uploads only what can also be embedded in a course.';
$string['stream:edit'] = 'Edit recordings';
$string['stream:manage'] = 'Manage and view meetings';
$string['stream:view'] = 'View recordings';
$string['streamcategoryid'] = 'Stream category ID';
$string['streamdashboard'] = 'Open Stream Dashboard';
$string['streamkey'] = 'Stream key';
$string['streamkey_desc'] = 'To obtain the key, please <a href="https://stream-platform.cloud/" target="_blank">visit here</a>.';
$string['streamurl'] = 'Stream URL';
$string['syncmteams'] = 'Sync MS Teams';
$string['teams'] = 'Microsoft Teams';
$string['teamsusersfilter'] = 'Filter users list';
$string['teamssharepointsite'] = 'SharePoint site (Teams recordings library)';
$string['teamssharepointsite_desc'] =
        'Required for Teams indexing (unless you enable Legacy below). Microsoft Graph site identifier for the SharePoint site where recordings are stored — for example contoso.sharepoint.com:/sites/RecordingsSite:. ' .
        'When this field is set, all drives on the site and all folders are scanned for video files. Requires app permissions such as Sites.Read.All and Files.Read.All.';
$string['teamslegacyonedrive'] = 'Legacy OneDrive / groups index';
$string['teamslegacyonedrive_desc'] =
        'Only if you are not using the SharePoint site field above: slow path that lists Entra groups, keeps only groups whose owners include "moodle@" in the email, then scans those owners\' OneDrives. Leave unchecked when using SharePoint site indexing above.';
$string['teamsfallbackemail'] = 'Teams Stream owner email (fallback)';
$string['teamsfallbackemail_desc'] =
        'Optional. When Graph does not return a creator email for a SharePoint file, this address is used as the Stream uploader. If empty, the primary site admin email is used.';
$string['tenantid'] = 'Tenant ID';
$string['topic'] = 'Topic';
$string['unicko'] = 'Unicko';
$string['user_type'] = 'User type';
$string['uuid'] = 'UUID';
$string['valid'] = 'Valid';
$string['video_quality'] = 'Video quality';
$string['views'] = 'Views';
$string['webex'] = 'Webex';
$string['webexjwt'] = 'JWT';
$string['zoom'] = 'Zoom';
$string['defaultcollectionmode'] = 'Default collection mode';
$string['defaultcollectionmode_desc'] = 'When enabled, the first mod_stream instance created in a course will have collection_mode set to true, allowing multiple videos to be grouped together.';
$string['hours'] = 'hours';
$string['never'] = 'Never';
$string['studentaccessdisabled'] = 'Student access to the recordings dashboard has been disabled by the administrator.';
$string['zoom_delete_after_hours'] = 'Delete Zoom recording after embedding';
$string['zoom_delete_after_hours_desc'] = 'For Zoom only: delete the recording from Zoom cloud this many hours after it has been indexed and embedded in the course. Frees Zoom storage; playback in Moodle continues from the embedded copy if using Stream storage.';
$string['zoom_account_stats'] = 'Zoom account statistics';
$string['zoom_account_stats_heading_desc'] = 'View account statistics (users, licensed vs basic, storage usage). <a href="{$a}">Open Zoom account statistics</a>';
$string['zoom_stats_zoom_only'] = 'This page is available only when the platform is set to Zoom.';
$string['zoom_stats_error'] = 'Could not load Zoom statistics:';
$string['zoom_stats_metric'] = 'Metric';
$string['zoom_stats_value'] = 'Value';
$string['zoom_stats_total_users'] = 'Total users';
$string['zoom_stats_licensed_users'] = 'Users with license';
$string['zoom_stats_basic_users'] = 'Users without license';
$string['zoom_stats_total_licenses'] = 'Licenses in account';
$string['zoom_stats_storage_used'] = 'Storage used (cloud recordings)';
$string['zoom_stats_storage_gb'] = '{$a->gb} GB';
$string['zoom_stats_storage_na'] = 'Not available';
$string['zoom_revoke_inactive_license'] = 'Revoke license from inactive users';
$string['zoom_revoke_inactive_license_desc'] = 'When enabled (Zoom only), a scheduled task will set licensed users to Basic when: (1) last login was at least 6 hours ago, (2) the user is not currently in a meeting, and (3) the user has no meeting scheduled in the next 2 hours. Frees licenses for reassignment. Requires Zoom scopes: user:read:admin, user:write:admin; dashboard_meetings:read:admin is required to detect users in live meetings.';
$string['revoke_zoom_license_task'] = 'Revoke Zoom license from inactive users';
$string['zoom_revoke_excluded_groups'] = 'Exclude Zoom groups from revoke';
$string['zoom_revoke_excluded_groups_heading_desc'] = 'Choose Zoom groups to exclude from the revoke mechanism. Users in these groups will never have their license revoked. <a href="{$a}">Manage excluded Zoom groups</a>';
$string['zoom_revoke_excluded_groups_desc'] = 'Select Zoom groups whose users should be excluded from the revoke-inactive-license mechanism.';
$string['zoom_revoke_excluded_groups_error'] = 'Could not load Zoom groups. Make sure the Zoom app has the required scopes (group:read:admin).';
$string['zoom_auto_license_teachers_first_login'] = 'Auto-license teachers on first login';
$string['zoom_auto_license_teachers_first_login_desc'] = 'Zoom only: when a user with the Teacher or Editing teacher role logs in for the first time, the plugin will check their Zoom user by email and assign a Licensed account if they are not already licensed. This runs only once per user.';
$string['zoom_auto_license_roles'] = 'Roles eligible for auto-licensing';
$string['zoom_auto_license_roles_desc'] = 'Select which Moodle roles should receive a Zoom license automatically on first login (when enabled).';
$string['aicreatequestionsmenu'] = 'Create questions from lesson recordings';
$string['addquestionfromrecording'] = 'Add question from recording';
$string['questionfromvideopickvideo'] = 'Choose a lesson recording that has captions (only those are listed). Ten videos per page.';
$string['questionfromvideosearchheading'] = 'Find a recording';
$string['questionfromvideosearchlabel'] = 'Search';
$string['questionfromvideosearchplaceholder'] = 'Search by title or ID…';
$string['questionfromvideosearchsubmit'] = 'Search';
$string['questionfromvideosearchclear'] = 'Clear filter';
$string['questionfromvideosearchactive'] = 'Filtered by: "{$a->q}"';
$string['questionfromvideosearchnoresults'] = 'No recordings match your search.';
$string['questionfromstreammissingconfig'] = 'Stream URL or API key is not configured for this site.';
$string['questionfromstreamnoemail'] = 'Your user profile has no email address; Stream videos cannot be loaded.';
$string['questionfromstreaminvalidresponse'] = 'Stream returned an invalid response. Please try again later.';
$string['questionfromstreamnovideos'] = 'No videos with captions were found for your account.';
$string['questionfromstreampageinfo'] = 'Showing {$a->from}–{$a->to} of {$a->total}';
$string['questionfromstreamuntitled'] = '(Untitled)';
$string['questionfromstreamapierror'] = 'Could not load videos from Stream: {$a}';
$string['questionfromvideosectiongenerate'] = 'Generate questions from subtitles';
$string['questionfromvideoquestioncount'] = 'Number of questions to generate';
$string['questionfromvideoqtypelabel'] = 'Question type';
$string['questionfromstreamgenerate'] = 'Generate questions';
$string['questionfromstreamgeneratesuccess'] = 'Questions were generated. Review the results below.';
$string['questionfromstreamgeneratefailed'] = 'Could not generate questions. Please try again or check the video and Stream settings.';
$string['questionfromstreampickvideo'] = 'Select a video from the list first.';
$string['questionfromstreampickvideorequired'] = 'You must select a lesson recording (click a thumbnail above) before generating questions.';
$string['questionfromstreamformvideohint'] = 'Select a recording above first (click its thumbnail), then set the options below.';
$string['questionfromstreaminvalidvideoid'] = 'Invalid video selected.';
$string['questionfromstreambloomlabel'] = 'Bloom level';
$string['questionfromstreambankcategoryname'] = '{$a->title} [video ID {$a->videoid}]';
$string['questionfromstreamnocatcap'] = 'You need permission to manage question categories in this course to save generated questions.';
$string['questionfromstreamsavefailed'] = 'Could not save questions to the question bank{$a}.';
$string['questionfromstreamimportnone'] = 'No questions were returned for saving.';
$string['questionfromstreamimporttype'] = 'The generated questions did not match the selected type. Try generating again.';
$string['questionfromvideoqtype_multichoice'] = 'Multiple choice';
$string['questionfromvideoqtype_shortanswer'] = 'Short answer';
$string['questionfromvideoqtype_truefalse'] = 'True / false';
$string['qgenreporttitle'] = 'Questions from recordings — usage report';
$string['qgenreportdatefrom'] = 'From date';
$string['qgenreportdateto'] = 'To date';
$string['qgenreportfilter'] = 'Show report';
$string['qgenreportperiod'] = 'Period: {$a->from} – {$a->to}';
$string['qgenreportsummary'] = 'Summary';
$string['qgenreportmetric'] = 'Metric';
$string['qgenreportvalue'] = 'Value';
$string['qgenreportcourses'] = 'Courses';
$string['qgenreportquestions'] = 'Questions created';
$string['qgenreportgenerations'] = 'Generation runs';
$string['qgenreportusers'] = 'Users';
$string['qgenreportbytype'] = 'By question type';
$string['qgenreportbycourse'] = 'By course';
$string['qgenreportnodata'] = 'No data for the selected period.';
$string['qgenreportcoursedeleted'] = 'Deleted course (#{$a})';
$string['viewlogs'] = 'View logs';
$string['recordinglogs'] = 'Recording logs';
$string['confirmrecover'] = 'Restore this recording from the meeting server? On Zoom, a file that was deleted and is still in the trash is restored from there.';
$string['recoverfromzoom'] = 'Recording #{$a} was restored from Zoom and queued for upload again.';
$string['recoverfromzoomfailed'] = 'Restoring recording #{$a} from Zoom failed. The details were saved in the recording log.';
$string['nologs'] = 'There are no log entries for this recording yet.';
$string['logstablenotready'] = 'The recording log table is not installed yet. Open Site administration → Notifications and run the Stream upgrade, then open this page again.';
$string['logsuccess'] = 'Succeeded';
$string['logfailed'] = 'Failed';
$string['logmessage'] = 'Message';
$string['logdetail'] = 'Detail';
$string['logtime'] = 'Time';
$string['loguser'] = 'User';
$string['logaction'] = 'Action';
$string['actionrecover'] = 'Restore';
$string['actiondownload'] = 'Download';
$string['directdownload'] = 'Direct download';
$string['downloadlogged'] = 'Recording #{$a} was downloaded.';
$string['downloadloggedfailed'] = 'Downloading recording #{$a} failed.';
