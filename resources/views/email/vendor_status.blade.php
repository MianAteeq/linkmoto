<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Motonos Email Template</title>
    <style>
        /* Loading your local Coolvetica font for the heading */
        @font-face {
            font-family: 'Coolvetica';
            src: url('coolvetica.otf') format('opentype');
            font-weight: normal;
            font-style: normal;
        }
    </style>
</head>

<body style="margin: 0; padding: 0; background-color: #ffffff;">

    <table align="center" border="0" cellpadding="0" cellspacing="0" width="600"
        style="border-collapse: collapse; max-width: 600px; width: 100%; font-family: Arial, Helvetica, sans-serif; background-color: #ffffff; margin: 20px auto;">

        <tr>
            <td height="4" style="background-color: #f26522; line-height: 0; font-size: 0;">&nbsp;</td>
        </tr>

        <tr>
            <td align="center" style="padding: 25px 0;">
                <img src="https://motonos.com/uploads/cms/minilogo.png" alt="MOTONOS" width="160"
                    style="display: block; border: 0;">
            </td>
        </tr>

        <tr>
            <td height="4" style="background-color: #f26522; line-height: 0; font-size: 0;">&nbsp;</td>
        </tr>
        <!-- APPLICATION RECEIVED CONTENT -->
       <tr>
    <td align="center" style="padding: 50px 40px; background-color: #ffffff;">

       

        <p style="margin: 0 0 20px 0; font-size: 16px; line-height: 1.7; color: #555555; font-family: Arial, Helvetica, sans-serif; text-align: left;">
            Hi {{ $user->name }},
        </p>

        <p style="margin: 0 0 25px 0; font-size: 17px; line-height: 1.8; color: #333333; font-family: Arial, Helvetica, sans-serif; text-align: left;">
            Your application has been approved — welcome to Motonos.
        </p>

        <p style="margin: 0 0 30px 0; font-size: 16px; line-height: 1.8; color: #555555; font-family: Arial, Helvetica, sans-serif; text-align: left;">
            To activate your account and start managing your business with Motonos, please complete the final setup steps below.
        </p>

        <!-- CTA BUTTON -->
        <table border="0" cellspacing="0" cellpadding="0" align="center" style="margin-bottom: 35px;">
            <tr>
                <td align="center" bgcolor="#f26522" style="border-radius: 6px;">
                    <a href="{{route('website.vendor.login')}}" target="_blank"
                       style="font-size: 16px; font-family: Arial, Helvetica, sans-serif; color: #ffffff; text-decoration: none; padding: 14px 34px; display: inline-block; font-weight: bold;">
                        Business Manager
                    </a>
                </td>
            </tr>
        </table>

        @if (config('commercial_billing.enabled') && $user->application_status === 'ACCEPTED' && $user->profile?->requested_commercial_plan_id)
            <p>Check your subscription status in <a href="{{ route('vender.commercial.billing') }}">Billing and subscription</a>.</p>
        @endif

        <!-- NEXT STEPS BOX -->
        <table width="100%" border="0" cellspacing="0" cellpadding="0"
               style="background-color: #f8f8f8; border-left: 4px solid #f26522; border-radius: 6px; margin-bottom: 30px;">
            <tr>
                <td style="padding: 22px;">

                    <p style="margin: 0 0 16px 0; font-size: 15px; color: #111111; font-weight: bold; font-family: Arial, Helvetica, sans-serif;">
                        What You Need To Do Next
                    </p>

                    <ul style="padding-left: 18px; margin: 0; color: #555555; font-size: 14px; line-height: 1.9; font-family: Arial, Helvetica, sans-serif;">
                        <li>Verify your business by uploading the required documents</li>
                        <li>Set up your trade unit (to start managing quotes, bookings, jobs, and invoicing in one place)</li>
                       
                    </ul>

                </td>
            </tr>
        </table>

        <!-- SUPPORT BOX -->
        

        <p style="margin: 0 0 20px 0; font-size: 15px; line-height: 1.8; color: #555555; font-family: Arial, Helvetica, sans-serif; text-align: left;">
           You’re just a couple of steps away from being fully set up.
        </p>
        <p style="margin: 0 0 20px 0; font-size: 15px; line-height: 1.8; color: #555555; font-family: Arial, Helvetica, sans-serif; text-align: left;">
          If you need any help, just reply to this email or contact us at support@motonos.com - we’re happy to assist.
        </p>

        <p style="margin: 40px 0 0 0; font-size: 16px; line-height: 1.7; color: #555555; font-family: Arial, Helvetica, sans-serif; text-align: left;">
            Best regards,<br>
           Motonos Team
        </p>

    </td>
</tr>

        <!-- FOOTER -->
        <tr>
            <td height="4" style="background-color: #f26522; line-height: 0; font-size: 0;">
                &nbsp;
            </td>
        </tr>
       
        <tr>
            <td align="center" style="padding: 15px 20px 5px 20px">
                <p style="font-family: Arial, Helvetica, sans-serif; font-weight: normal; font-size: 12px; color: #555555; line-height: 1.5; margin: 0 0 5px 0; text-align: center;">
                    Need help?
                </p>

                <p style="font-family: Arial, Helvetica, sans-serif; font-weight: normal; font-size: 12px; color: #555555; margin: 0 0 15px 0; text-align: center;">
                    Reply to this email or contact us at support@motonos.com
                </p>

                <p style="font-family: Arial, Helvetica, sans-serif; font-weight: normal; font-size: 12px; color: #555555; margin: 0 0 5px 0; text-align: center;">
                   © 2026 Motonos. All rights reserved.
                </p>

            </td>
        </tr>

        <tr>
            <td height="4" style="background-color: #f26522; line-height: 0; font-size: 0;">&nbsp;</td>
        </tr>

    </table>

</body>

</html>
