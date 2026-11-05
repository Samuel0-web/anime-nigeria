<?php
/**
 * Help Centre content, installed by database/seeders/install-help-content.php.
 * Every category is created hidden and every article is created as a draft. Nothing here is published.
 * Articles are practical how-to and troubleshooting. Each one states only what the source shows.
 * HTML allowed: p, h2, h3, strong, em, ul, ol, li (list text wrapped in p) and the note callout
 * <aside data-callout="note"><p>...</p></aside>. No links.
 */
return [
    'categories' => [
        ['name' => 'Account & Sign-in', 'icon' => 'fa-user',
            'description' => 'Creating an account, signing in, and fixing sign-in problems.'],
        ['name' => 'Security', 'icon' => 'fa-shield-halved',
            'description' => 'Two-factor authentication and the devices signed in to your account.'],
        ['name' => 'Notifications', 'icon' => 'fa-bell',
            'description' => 'Making sense of the notification and announcement counts.'],
        ['name' => 'Blog & Comments', 'icon' => 'fa-comments',
            'description' => 'Commenting on the Blog.'],
        ['name' => 'Help Centre & Bug Reports', 'icon' => 'fa-circle-question',
            'description' => 'Using the Help Centre and reporting problems.'],
        ['name' => 'Trivia & Leaderboard', 'icon' => 'fa-trophy',
            'description' => 'Trivia scoring and how the leaderboard ranks members.'],
    ],

    'articles' => [
        // ================================================================ Account & Sign-in
        [
            'slug' => 'cant-create-account',
            'category' => 'Account & Sign-in',
            'title' => "Why can't I create my account?",
            'description' => 'What each sign-up message means and how to fix it.',
            'tags' => ['sign up', 'register', 'account', 'email', 'error'],
            'html' => <<<'HTML'
<p>These are the messages you can see while creating an account, and what to do about each one.</p>
<ul>
<li><p><strong>An account with this email already exists.</strong> That address is already registered. Sign in instead, or use the Forgot password? link on the sign-in page if you cannot remember the password.</p></li>
<li><p><strong>An account with this email already exists. Please verify your email first.</strong> You signed up before but never confirmed your address. Find the verification email, or ask for a new one on the verification page.</p></li>
<li><p><strong>This email has already been verified. Sign in to continue.</strong> Your email is confirmed, but you never finished choosing a username. Sign in and you will be taken to that step.</p></li>
<li><p><strong>Enter a valid email address.</strong> Look for a typo or a stray space.</p></li>
<li><p><strong>You must agree to the Terms and Privacy Policy.</strong> Tick the agreement box before you continue.</p></li>
<li><p><strong>Password messages.</strong> Your password has to meet every rule, and both password boxes must match. See the article on password requirements.</p></li>
<li><p><strong>Too many attempts.</strong> Wait for the countdown to finish, then try again.</p></li>
</ul>
HTML,
        ],
        [
            'slug' => 'password-requirements',
            'category' => 'Account & Sign-in',
            'title' => 'What are the password requirements?',
            'description' => 'The exact rules a password must meet, including which symbols count.',
            'tags' => ['password', 'requirements', 'symbol', 'rules', 'sign up'],
            'html' => <<<'HTML'
<p>A password has to meet all four of these rules:</p>
<ul>
<li><p>At least 8 characters</p></li>
<li><p>At least one capital letter</p></li>
<li><p>At least one number</p></li>
<li><p>At least one symbol from this list: <strong>! @ # $ % &amp; * ? ,</strong></p></li>
</ul>
<p>The symbol rule is the one that catches people out. Only the symbols in that list count. Characters such as <strong>- _ . ^ ( )</strong> are allowed in a password, but they do not satisfy the symbol rule on their own, so include at least one from the list as well.</p>
<p>When you sign up or reset your password, you type the password twice and both boxes must match. While you type, the rules light up as you meet them. When you change your password from your profile, you also need to enter your current password.</p>
HTML,
        ],
        [
            'slug' => 'verification-email-not-arriving',
            'category' => 'Account & Sign-in',
            'title' => "I didn't get my verification email",
            'description' => 'What to try when the confirmation email is missing, and what to do when its link does not work.',
            'tags' => ['verification', 'email', 'confirm', 'spam', 'resend'],
            'html' => <<<'HTML'
<p>After you sign up we email you a link to confirm your address. You cannot sign in until you have used it.</p>
<h2>Try these in order</h2>
<ol>
<li><p>Check your spam or junk folder, and check that you typed your email address correctly.</p></li>
<li><p>Wait a minute or two, then use the resend option on the verification page. You can only ask for another email once every 60 seconds, and the page counts down for you.</p></li>
<li><p>Use the newest email. Each new email replaces the previous link, so older links stop working.</p></li>
</ol>
<aside data-callout="note"><p>The page says an email was sent even when no account uses that address. A typo in your email will not show an error, it just means the email goes nowhere. If you think you mistyped it, sign up again with the correct address.</p></aside>
<h2>When the link does not work</h2>
<ul>
<li><p><strong>This verification link has expired.</strong> Links last 24 hours. Ask for a new one.</p></li>
<li><p><strong>This verification link is invalid, has already been used, or has expired.</strong> The link was already used, or a newer email replaced it. Try signing in. If your email was verified, you will get in.</p></li>
<li><p><strong>This email has already been verified.</strong> There is nothing more to do. Sign in.</p></li>
</ul>
HTML,
        ],
        [
            'slug' => 'choosing-a-username',
            'category' => 'Account & Sign-in',
            'title' => 'What can I use as a username?',
            'description' => 'The username rules, when you choose one, and why a name might be refused.',
            'tags' => ['username', 'rules', 'taken', 'reserved'],
            'html' => <<<'HTML'
<p>You choose your username once, right after your email is verified, or after your first Google sign-in. Until you do, your account is not finished.</p>
<h2>The rules</h2>
<ul>
<li><p>3 to 20 characters</p></li>
<li><p>Letters, numbers and underscores only. Spaces, dots and hyphens are not allowed.</p></li>
<li><p>It must not already be taken.</p></li>
<li><p>Some names are reserved and cannot be used.</p></li>
</ul>
<p>As you type, the page checks the name and tells you if it is available. You can only continue once it says <em>Username is available</em>.</p>
<p>If you try a lot of names that turn out to be taken or reserved, you will see <em>Too many attempts</em>. Wait for the countdown, then try again.</p>
<p>You can change your username later from Edit Profile on your Profile page. The same rules apply.</p>
HTML,
        ],
        [
            'slug' => 'cant-sign-in',
            'category' => 'Account & Sign-in',
            'title' => "I can't sign in. What do the messages mean?",
            'description' => 'Every sign-in message explained, with what to do next.',
            'tags' => ['sign in', 'login', 'error', 'password', 'email'],
            'html' => <<<'HTML'
<ul>
<li><p><strong>Invalid email or password.</strong> Either the email or the password is wrong, and the site does not say which. Check for typos and caps lock. If you are not sure of the password, use the Forgot password? link.</p></li>
<li><p><strong>Please verify your email before signing in.</strong> You have not used the link we emailed you yet. See the article on the verification email.</p></li>
<li><p><strong>This account uses Google Sign-In. Please continue with Google.</strong> The account was created with Google and has no password. Use the Continue with Google button instead.</p></li>
<li><p><strong>Too many attempts.</strong> Too many failed tries in a row. Wait for the countdown, then try again.</p></li>
</ul>
<h2>When sign-in works but takes you somewhere else</h2>
<ul>
<li><p><strong>A screen asking for a code.</strong> Two-factor authentication is on for your account. Enter the 6-digit code from your authenticator app, or choose Use a recovery code instead.</p></li>
<li><p><strong>A screen asking you to choose a username.</strong> You never finished creating your account. Choose one and you are in.</p></li>
</ul>
HTML,
        ],
        [
            'slug' => 'reset-forgotten-password',
            'category' => 'Account & Sign-in',
            'title' => 'How do I reset a forgotten password?',
            'description' => 'Steps to reset your password, and why the reset link might not work.',
            'tags' => ['password', 'reset', 'forgot', 'email', 'link'],
            'html' => <<<'HTML'
<ol>
<li><p>On the sign-in page, choose Forgot password? and enter the email you signed up with.</p></li>
<li><p>Open the email and click the link within 10 minutes. After that it expires.</p></li>
<li><p>Enter a new password, twice. It has to meet the password rules.</p></li>
</ol>
<h2>If it does not work</h2>
<ul>
<li><p><strong>No email arrives.</strong> The page says an email was sent even if no account uses that address, so a typo will not show an error. Check your spam folder and the spelling, then ask again after the countdown.</p></li>
<li><p><strong>This password reset link has expired.</strong> The link only lasts 10 minutes. Start again from the sign-in page.</p></li>
<li><p><strong>This password reset link is invalid.</strong> A link works once. If you have already used it, start again.</p></li>
<li><p><strong>This account uses Google Sign-In.</strong> Accounts created with Google have no password to reset. Continue with Google.</p></li>
</ul>
<aside data-callout="note"><p>Resetting your password signs you out on every device, including ones that were set to remember you. Sign in again with the new password.</p></aside>
HTML,
        ],
        [
            'slug' => 'google-sign-in-accounts',
            'category' => 'Account & Sign-in',
            'title' => 'I signed up with Google. Why is there no password?',
            'description' => 'What is different about accounts created with Google, including passwords and two-factor.',
            'tags' => ['google', 'password', 'sign in', 'two-factor'],
            'html' => <<<'HTML'
<p>An account created with Google is tied to your Google account. It has no password on Anime Nigeria.</p>
<ul>
<li><p><strong>Signing in.</strong> Always use Continue with Google. Entering your email and a password shows <em>This account uses Google Sign-In</em>.</p></li>
<li><p><strong>Forgot password.</strong> There is nothing to reset. The reset page shows the same Google message.</p></li>
<li><p><strong>Two-factor authentication.</strong> In Settings it shows as managed by Google. To add extra protection, turn on 2-step verification in your Google Account settings.</p></li>
<li><p><strong>Your username.</strong> After your first Google sign-in you are asked to choose a username. Your account is not finished until you do.</p></li>
</ul>
HTML,
        ],
        [
            'slug' => 'too-many-attempts',
            'category' => 'Account & Sign-in',
            'title' => "Why does it say 'Too many attempts'?",
            'description' => 'What the attempt limit is, which actions have one, and how to get past it.',
            'tags' => ['too many attempts', 'locked out', 'cooldown', 'wait'],
            'html' => <<<'HTML'
<p>To protect accounts, the site limits repeated failed attempts. It applies to signing in, creating an account, asking for password reset or verification emails, and entering two-factor codes.</p>
<ol>
<li><p>Wait for the countdown on the screen to reach zero. You cannot speed it up.</p></li>
<li><p>Do not keep retrying while you wait. Check what you are typing first.</p></li>
<li><p>If you are not sure of your password, use the forgot password link instead of guessing.</p></li>
</ol>
<p>A successful sign-in clears the sign-in limit.</p>
HTML,
        ],
        [
            'slug' => 'signed-out-unexpectedly',
            'category' => 'Account & Sign-in',
            'title' => 'Why was I signed out?',
            'description' => 'The reasons you can be signed out without choosing to, and how to stay signed in.',
            'tags' => ['signed out', 'session', 'remember me', 'password'],
            'html' => <<<'HTML'
<p>These are the reasons you can find yourself signed out:</p>
<ul>
<li><p><strong>Your password was changed.</strong> Changing it signs out every other device. Resetting it by email signs out everything, including remembered devices.</p></li>
<li><p><strong>You signed that device out from Active Sessions.</strong> Signing out one session, or all other sessions, ends them straight away.</p></li>
<li><p><strong>A sign-in lasts at most 30 days.</strong> After that you need to sign in again, even if you were active.</p></li>
</ul>
<h2>Staying signed in</h2>
<p>If you tick Remember me when you sign in, the site can sign you back in automatically on that device.</p>
<aside data-callout="note"><p>If you were signed out and you did not change your password or sign anything out, check Active Sessions in Settings, and change your password if anything looks unfamiliar.</p></aside>
HTML,
        ],
        [
            'slug' => 'change-name-username-password',
            'category' => 'Account & Sign-in',
            'title' => 'How do I change my name, username or password?',
            'description' => 'Where to edit your profile details and what to know before changing your password.',
            'tags' => ['profile', 'name', 'username', 'password', 'edit'],
            'html' => <<<'HTML'
<ol>
<li><p>Open your Profile page.</p></li>
<li><p>Choose Edit Profile.</p></li>
<li><p>Change your full name or username. To change your password, open the Change Password section first. Then choose Save Changes.</p></li>
</ol>
<ul>
<li><p><strong>Username.</strong> The same rules apply as when you first chose it. If another member has the name, you will see <em>That username is already taken</em>.</p></li>
<li><p><strong>Password.</strong> Enter your current password, then the new one twice. The new password has to meet the password rules. Leave the password boxes empty to keep your current password. Accounts created with Google have no Change Password section.</p></li>
<li><p><strong>Save Changes is greyed out.</strong> It only turns on once you change something.</p></li>
</ul>
HTML,
        ],
        [
            'slug' => 'profile-picture-wont-upload',
            'category' => 'Account & Sign-in',
            'title' => "Why won't my profile picture upload?",
            'description' => 'The picture types and size limit, and how to fix an upload that is refused.',
            'tags' => ['profile picture', 'avatar', 'upload', 'png', 'jpg'],
            'html' => <<<'HTML'
<p>On your Profile page choose Edit Profile, then click the pencil on your picture to choose a new one. The change is only saved when you choose Save Changes. If a picture is refused, it is almost always one of these:</p>
<ul>
<li><p><strong>Please choose a PNG or JPG image</strong> (or <strong>Only PNG and JPG images are allowed</strong>). WebP, GIF and HEIC (the default on some phones) are refused. Save or export the picture as a JPG or PNG and try again.</p></li>
<li><p><strong>Image must be under 2MB</strong> (or <strong>Avatar must not exceed 2MB</strong>). Save the picture at a smaller size.</p></li>
<li><p><strong>Invalid image.</strong> The file is not a real image. Renaming a file does not change what it is. Export it properly from an image app.</p></li>
</ul>
<p>To remove your picture, choose Remove under it and confirm. Your initials are shown instead, and the change is saved when you choose Save Changes.</p>
HTML,
        ],

        // ================================================================ Security
        [
            'slug' => 'set-up-two-factor',
            'category' => 'Security',
            'title' => 'How do I set up two-factor authentication?',
            'description' => 'Step by step: link an authenticator app, verify it, and save your backup codes.',
            'tags' => ['two-factor', '2fa', 'authenticator', 'qr code', 'backup codes'],
            'html' => <<<'HTML'
<p>You need an authenticator app on your phone, such as Google Authenticator or Authy.</p>
<ol>
<li><p>Open Settings. Under Security, next to Two-factor authentication, choose Set up, then Continue.</p></li>
<li><p>Scan the QR code with your authenticator app. If you cannot scan it, choose <em>Trouble scanning?</em> to show a setup key you can type into the app. There is a button to copy it.</p></li>
<li><p>Enter the 6-digit code your app shows and choose Verify and continue.</p></li>
<li><p>Save your backup codes. Choose Download backup codes, tick the box to confirm you saved them, then choose Finish setup.</p></li>
</ol>
<aside data-callout="note"><p>Your backup codes are shown only once and cannot be shown again. There are ten, and each one works a single time. Keep them somewhere safe. The sign-in screen calls them recovery codes.</p></aside>
<h2>Good to know</h2>
<ul>
<li><p>You have 10 minutes to finish step 3. After that the setup expires and you start again.</p></li>
<li><p>If you close the window before verifying, the setup is cancelled. You will be asked to confirm first.</p></li>
<li><p>Accounts created with Google cannot set this up here. See the article on Google accounts.</p></li>
</ul>
HTML,
        ],
        [
            'slug' => 'two-factor-code-rejected',
            'category' => 'Security',
            'title' => 'My two-factor code is rejected',
            'description' => 'The usual reasons an authentication code fails and how to fix each one.',
            'tags' => ['two-factor', '2fa', 'code', 'invalid', 'authenticator'],
            'html' => <<<'HTML'
<p>If you see <em>Invalid authentication code</em>, check these in order:</p>
<ol>
<li><p><strong>Wait for a fresh code.</strong> Codes change about every 30 seconds. Enter the new one straight away.</p></li>
<li><p><strong>Check your phone's clock.</strong> Codes depend on the time on your phone. If the clock is wrong, even slightly, codes fail. Turn on automatic date and time, then try again.</p></li>
<li><p><strong>Use the right entry.</strong> If your app lists several accounts, pick the one named Anime Nigeria.</p></li>
<li><p><strong>Type exactly 6 digits.</strong> No spaces or dashes.</p></li>
</ol>
<h2>Other things that can happen</h2>
<ul>
<li><p><strong>Too many attempts.</strong> Repeated wrong codes make you wait. Wait for the countdown.</p></li>
<li><p><strong>Your two-factor authentication session has expired.</strong> After you enter your password you have 10 minutes to enter the code. After that, sign in again.</p></li>
<li><p><strong>No code at all.</strong> If you cannot get to your app, choose Use a recovery code instead and enter one of your backup codes.</p></li>
</ul>
HTML,
        ],
        [
            'slug' => 'lost-phone-or-backup-codes',
            'category' => 'Security',
            'title' => 'I lost my phone or my backup codes',
            'description' => 'What you can do with a backup code, and what to do if you have neither a phone nor codes.',
            'tags' => ['two-factor', '2fa', 'backup codes', 'lost phone', 'recovery'],
            'html' => <<<'HTML'
<h2>If you still have a backup code</h2>
<p>Your backup codes are the same thing as the recovery codes the sign-in screen asks for. On the code screen, choose <em>Use a recovery code instead</em>, type one into the Recovery Code box, then choose Verify Recovery Code.</p>
<ul>
<li><p>Each of your ten codes works once. A used code is gone.</p></li>
<li><p>A code is 10 characters made of numbers and the letters A to F. There is no letter O, so a round character is a zero.</p></li>
<li><p>Capital letters do not matter.</p></li>
</ul>
<h2>If you can still sign in</h2>
<p>Turn two-factor authentication off and set it up again to get a new set of backup codes. See the articles on turning it off and setting it up.</p>
<h2>If you have no phone and no codes</h2>
<p>You cannot finish signing in on your own. Backup codes are not stored in a readable form, so they cannot be shown or read out to you. Use the Contact page to reach the team.</p>
<aside data-callout="note"><p>Save your backup codes in a password manager, or print them and keep them somewhere safe, as soon as you set up two-factor authentication.</p></aside>
HTML,
        ],
        [
            'slug' => 'turn-off-two-factor',
            'category' => 'Security',
            'title' => 'How do I turn off two-factor authentication?',
            'description' => 'The steps to disable two-factor authentication, which needs your password.',
            'tags' => ['two-factor', '2fa', 'disable', 'turn off'],
            'html' => <<<'HTML'
<ol>
<li><p>Open Settings. Under Security, next to Two-factor authentication, choose Manage.</p></li>
<li><p>Choose Disable, then Continue to confirm.</p></li>
<li><p>Enter your current password and choose Disable 2FA.</p></li>
</ol>
<ul>
<li><p>If you enter the wrong password too many times you have to wait for a countdown before trying again.</p></li>
<li><p>If you turn it on again later you get a new set of backup codes.</p></li>
<li><p>Accounts created with Google show two-factor as managed by Google, so there is nothing to turn off here.</p></li>
</ul>
HTML,
        ],
        [
            'slug' => 'active-sessions-unknown-device',
            'category' => 'Security',
            'title' => "A session shows a device or place I don't recognise",
            'description' => 'How to read the Active Sessions list, why locations can look wrong, and what to do about a session you do not know.',
            'tags' => ['sessions', 'devices', 'location', 'sign out', 'security'],
            'html' => <<<'HTML'
<p>Open Settings, then choose Manage next to Active Sessions. Every device and browser signed in to your account is listed.</p>
<h2>What each row shows</h2>
<ul>
<li><p>The browser and platform, for example Chrome and Android.</p></li>
<li><p>An approximate location, and when it was last active. <strong>Current session</strong> marks the one you are using.</p></li>
<li><p>The IP address it signed in from.</p></li>
</ul>
<h2>Why the location can look wrong</h2>
<p>The location is a rough guess made from the IP address when that device signed in. Mobile networks and VPNs often make it look like another city or country. That does not mean someone is there. Some rows say Location unavailable because it could not be worked out. The last active time can also be a few minutes behind.</p>
<h2>If you do not recognise a session</h2>
<ol>
<li><p>Choose Sign out on that row. To remove everything except the device you are using, choose Sign out all other sessions.</p></li>
<li><p>Change your password. This signs out every other device too.</p></li>
<li><p>Turn on two-factor authentication.</p></li>
</ol>
HTML,
        ],

        // ================================================================ Notifications
        [
            'slug' => 'notification-count-wont-clear',
            'category' => 'Notifications',
            'title' => "The unread count on the bell won't clear",
            'description' => 'Why the notification or Announcements number can look stuck, and what is normal.',
            'tags' => ['notifications', 'unread', 'count', 'announcements', 'badge'],
            'html' => <<<'HTML'
<p>The number on the bell, and the number next to Announcements, can look stuck. Both of these are normal:</p>
<ul>
<li><p><strong>Opening the Notifications page is what marks your notifications as read.</strong> The count goes down after you open it.</p></li>
<li><p><strong>A notification that arrives while the page is open stays unread.</strong> It is marked as read the next time you open the page, so a count of 1 straight after reading the rest is expected.</p></li>
<li><p><strong>The Announcements number clears when you open the Announcements page.</strong> It goes up by itself when a new announcement is published.</p></li>
</ul>
<p>Counts update on their own, so you never need to refresh to see a new one. If a number still looks wrong after you have opened the page, refresh once.</p>
HTML,
        ],

        // ================================================================ Blog & Comments
        [
            'slug' => 'comment-wont-post',
            'category' => 'Blog & Comments',
            'title' => "Why can't I post my comment?",
            'description' => 'The messages you can get when posting a comment or reply, and what each one means.',
            'tags' => ['comments', 'error', 'post', 'reply', 'limit'],
            'html' => <<<'HTML'
<ul>
<li><p><strong>Write something before posting.</strong> The comment is empty.</p></li>
<li><p><strong>Comments are limited to 500 characters.</strong> Shorten it, or split it into two comments.</p></li>
<li><p><strong>You are commenting too quickly. Please wait a moment.</strong> You can post up to 10 comments a minute. Wait a short while and post again.</p></li>
<li><p><strong>That article is not available.</strong> The article has been unpublished or removed, so it can no longer take comments.</p></li>
<li><p><strong>That comment no longer exists</strong> or <strong>That comment was just removed.</strong> The comment you were replying to was deleted. Post your message as a new comment instead.</p></li>
<li><p><strong>Could not post your comment. Please try again.</strong> Something went wrong on our side. Try again in a moment.</p></li>
</ul>
<p>Banned words do not stop a comment from posting. They are replaced with [redacted] instead.</p>
HTML,
        ],
        [
            'slug' => 'edit-or-delete-comment',
            'category' => 'Blog & Comments',
            'title' => 'Can I edit or delete my comment?',
            'description' => 'You can delete your own comments but not edit them, and deleting also removes the replies beneath.',
            'tags' => ['comments', 'delete', 'edit', 'replies'],
            'html' => <<<'HTML'
<p>You can delete your own comments and replies. You cannot edit them. To change what you wrote, delete the comment and post it again.</p>
<h2>What gets deleted with it</h2>
<ul>
<li><p><strong>A main comment.</strong> Every reply under it is deleted too.</p></li>
<li><p><strong>A reply.</strong> That reply is deleted, along with any replies made to it. The comment above it and the other replies stay.</p></li>
</ul>
<aside data-callout="note"><p>A deleted comment is gone for good and cannot be restored.</p></aside>
<p>You can only delete your own comments. Trying to delete someone else's shows <em>You can only delete your own comments</em>.</p>
HTML,
        ],
        [
            'slug' => 'why-comment-shows-redacted',
            'category' => 'Blog & Comments',
            'title' => 'Why does my comment say [redacted]?',
            'description' => 'How banned words and phrases are handled in Blog comments.',
            'tags' => ['comments', 'redacted', 'banned words', 'moderation'],
            'html' => <<<'HTML'
<p>The team keeps a list of banned words and phrases for comments. When a comment contains one, that part is replaced with <strong>[redacted]</strong>.</p>
<ul>
<li><p>Your comment is still posted. Only the matching words are replaced.</p></li>
<li><p>Whole words only. A banned word does not affect longer words that merely contain it.</p></li>
<li><p>Capital letters make no difference.</p></li>
<li><p>A banned phrase matches whatever the spacing between its words.</p></li>
</ul>
<p>The list only applies to comments posted after a word was added. Comments that are already posted do not change when the list changes.</p>
HTML,
        ],
        [
            'slug' => 'why-only-some-replies',
            'category' => 'Blog & Comments',
            'title' => 'Why do I only see some of the replies?',
            'description' => 'How comments and replies load, so you can find the rest of a conversation.',
            'tags' => ['comments', 'replies', 'load more', 'thread'],
            'html' => <<<'HTML'
<p>Long conversations load in pieces so the page stays fast.</p>
<ul>
<li><p><strong>Comments.</strong> The newest main comments load first, 20 at a time. Load more to go further back.</p></li>
<li><p><strong>Replies.</strong> Each comment shows its first two replies, oldest first. Load more replies to see the rest of that thread, 10 at a time.</p></li>
</ul>
<p>When you reply to a reply, your message appears in the same thread and shows who you were answering.</p>
HTML,
        ],

        // ================================================================ Help Centre & Bug Reports
        [
            'slug' => 'how-to-report-a-bug',
            'category' => 'Help Centre & Bug Reports',
            'title' => 'How do I report a bug?',
            'description' => 'How to send the team a bug report from the Help Centre, with screenshots.',
            'tags' => ['bug', 'report', 'problem', 'screenshot', 'issue'],
            'html' => <<<'HTML'
<p>If something is not working properly, you can tell the team with a bug report. Open the Help Centre and choose Report a Bug.</p>
<h2>What to fill in</h2>
<ul>
<li><p><strong>What happened.</strong> Describe the problem in a few sentences, from 10 up to 3,000 characters. Say what you did and what you expected to happen.</p></li>
<li><p><strong>The page.</strong> You can name the page where you ran into the problem. This is optional.</p></li>
<li><p><strong>Screenshots.</strong> You can attach up to two images (PNG, JPG or WebP), each up to 2 MB. This is optional.</p></li>
</ul>
<aside data-callout="note"><p>Please do not include passwords or other private information in your description or your screenshots.</p></aside>
HTML,
        ],
        [
            'slug' => 'bug-report-wont-send',
            'category' => 'Help Centre & Bug Reports',
            'title' => "Why can't I send my bug report?",
            'description' => 'The reasons a bug report is not accepted and how to fix each one.',
            'tags' => ['bug', 'report', 'error', 'screenshot', 'upload'],
            'html' => <<<'HTML'
<ul>
<li><p><strong>The description is too short or too vague.</strong> Write a sentence or two about what happened, with at least 10 characters. Very short or repetitive text is refused.</p></li>
<li><p><strong>The description is too long.</strong> The limit is 3,000 characters.</p></li>
<li><p><strong>The page field is too long.</strong> Keep it under 500 characters.</p></li>
<li><p><strong>Too many screenshots.</strong> You can attach at most two.</p></li>
<li><p><strong>A screenshot is the wrong type or too big.</strong> Use PNG, JPG or WebP, 2 MB or smaller.</p></li>
<li><p><strong>Your account is not complete.</strong> You need to be signed in with a username before you can send reports.</p></li>
</ul>
<p>If you see a message that your report could not be saved, nothing was sent. Wait a moment and try again.</p>
HTML,
        ],
        [
            'slug' => 'what-a-bug-report-includes',
            'category' => 'Help Centre & Bug Reports',
            'title' => 'What information is sent with a bug report?',
            'description' => 'The details attached automatically to every bug report, and who can see them.',
            'tags' => ['bug', 'report', 'privacy', 'data', 'ip address'],
            'html' => <<<'HTML'
<p>When you send a bug report, the team receives what you wrote, the page you named and any screenshots. Some technical details are also added automatically, to help them reproduce the problem:</p>
<ul>
<li><p>Your username</p></li>
<li><p>Your IP address</p></li>
<li><p>Your browser and its version, your operating system and your device</p></li>
<li><p>The size of your browser window and screen</p></li>
<li><p>Your language and time zone</p></li>
<li><p>Whether your screen supports touch</p></li>
</ul>
<p>Your username comes from your account and cannot be changed in the form. Bug reports and screenshots can only be seen by administrators. Screenshots are stored privately and are never shown publicly.</p>
HTML,
        ],
        [
            'slug' => 'bug-report-data-retention',
            'category' => 'Help Centre & Bug Reports',
            'title' => 'How long are bug reports and screenshots kept?',
            'description' => 'When technical details and screenshots are deleted, and what is kept.',
            'tags' => ['bug', 'report', 'privacy', 'retention', 'delete'],
            'html' => <<<'HTML'
<h2>After a report is closed</h2>
<p>Once the team has closed a report, your IP address, your device and browser details and any screenshots are deleted automatically 90 days later. The words of the report and its status are kept until an administrator deletes the report.</p>
<h2>Deleting a report</h2>
<p>An administrator can delete a report completely at any time, including its screenshots.</p>
HTML,
        ],
        [
            'slug' => 'help-article-unavailable',
            'category' => 'Help Centre & Bug Reports',
            'title' => 'Why does a Help article say it is unavailable?',
            'description' => 'What to do when a Help Centre article or its link no longer opens.',
            'tags' => ['help', 'unavailable', 'missing', 'link'],
            'html' => <<<'HTML'
<p>An article can be unavailable for a few reasons. The team may have taken it down while they update it, its whole category may be hidden, or the link may have been mistyped.</p>
<p>Try searching for the topic. If the article has been replaced, the new one will show up in the results. If you cannot find what you need, contact the team.</p>
HTML,
        ],
    ],
];