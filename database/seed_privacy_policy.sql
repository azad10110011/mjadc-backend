-- Seed / update the editable Privacy Policy page content.
-- Safe to run more than once. Admins can later edit this from Admin Panel -> Pages.
INSERT INTO page_content (page_key, title, content, updated_by)
VALUES ('privacy-policy', 'Privacy Policy', '<p>This Privacy Policy explains how <strong>Miah Jinnah Alam Degree College</strong> (&ldquo;MJADC&rdquo;, &ldquo;the College&rdquo;, &ldquo;we&rdquo;, &ldquo;us&rdquo; or &ldquo;our&rdquo;) collects, uses, stores, shares and protects information when you use:</p>
<ul>
  <li>the MJADC website at <strong>www.mjadc.ac.bd</strong>;</li>
  <li>the <strong>MJADC Staff</strong> Android application (package <code>bd.ac.mjadc.portal</code>); and</li>
  <li>the <strong>MJADC Student</strong> Android application (package <code>bd.ac.mjadc.student</code>).</li>
</ul>
<p>These services together are referred to as the &ldquo;Services&rdquo;. The Services are an official institutional tool operated by the College for the administration of the College and its students, staff and authorised guardians. By using the Services you agree to this Policy.</p>

<h2>1. Who this Policy is for</h2>
<p>The Services are intended for use by the College&rsquo;s students, teachers, administrative staff, the principal, and authorised guardians. The Staff application is distributed only to College staff on College-authorised or College-managed devices. The applications are not directed at the general public, and we do not knowingly use them to collect information from anyone outside the College community.</p>

<h2>2. Information we collect</h2>
<h3>2.1 Account and profile information</h3>
<p>When an account is created for you by the College, we store information such as your name, role (student, teacher, staff, principal or guardian), class and roll (for students), user identifier, password (stored in hashed form), and contact details such as phone number and email address where provided to the College.</p>
<h3>2.2 Academic and administrative records</h3>
<p>To operate the College, the Services process academic and administrative records including attendance, examination entries and results, fee and payment records, notices, routines, syllabuses and similar institutional data that you create or that relate to you.</p>
<h3>2.3 Device permissions used by the mobile applications</h3>
<p>Depending on the features you use, the mobile applications may request the following Android permissions. Each permission is requested at the time the related feature is used, and you may decline it; declining may limit that specific feature only.</p>
<ul>
  <li><strong>Contacts (Staff app only).</strong> Used, with your consent, to let authorised staff import or save College-related contact information (for example, to maintain staff and guardian contact lists for official College communication). Contact data is accessed only when you actively use this feature.</li>
  <li><strong>Camera.</strong> Used to take photos or scan documents for College purposes, such as capturing a profile photo or uploading a required document or form.</li>
  <li><strong>Microphone.</strong> Used only where a feature explicitly records audio or requires audio input that you initiate.</li>
  <li><strong>Location.</strong> Used, where enabled, to support location-dependent features such as attendance or official field activity. Location is collected only while the relevant feature is in use and with your consent.</li>
  <li><strong>Photos, media and files.</strong> Used to let you select and upload documents, images or attachments (for example, notices, forms or supporting files) and to save downloaded files such as PDFs to your device.</li>
  <li><strong>Internet / network access.</strong> Used to connect the application to the College servers to send and receive the data described above.</li>
</ul>
<h3>2.4 Technical information</h3>
<p>Our servers automatically receive standard technical information such as IP address, device and browser type, and timestamps of requests, which is used to operate and secure the Services.</p>

<h2>3. How we use information</h2>
<p>We use the information described above only to:</p>
<ul>
  <li>authenticate users and provide access to the correct role and features;</li>
  <li>operate the College&rsquo;s academic and administrative functions (attendance, examinations, results, fees, notices and related tasks);</li>
  <li>enable features you choose to use that require a device permission (camera, files, contacts, location or microphone);</li>
  <li>communicate official College information to students, staff and authorised guardians; and</li>
  <li>maintain the security, integrity and proper functioning of the Services.</li>
</ul>
<p>We do not use the information for advertising, and we do not sell personal information. We do not use personal information for purposes unrelated to the operation of the College.</p>

<h2>4. How information is shared</h2>
<p>We do not sell or rent personal information. Information is shared only as follows:</p>
<ul>
  <li><strong>Within the College.</strong> Authorised College users (such as teachers, administrative staff, the principal and relevant guardians) can access the information necessary for their role.</li>
  <li><strong>Service providers.</strong> We use hosting and infrastructure providers to run the servers on which the Services operate. They process data only on our instructions to provide the Services.</li>
  <li><strong>Legal requirements.</strong> We may disclose information where required by applicable law or by a lawful request from a competent authority.</li>
</ul>

<h2>5. Data retention</h2>
<p>We retain personal and academic information for as long as necessary to fulfil the educational and administrative purposes described in this Policy and to meet the College&rsquo;s legal and record-keeping obligations. When information is no longer required, it is deleted or anonymised.</p>

<h2>6. Data security</h2>
<p>Access to the Services requires authentication, data is transmitted over encrypted (HTTPS) connections, and passwords are stored in hashed form. Access to administrative data is restricted according to each user&rsquo;s role. While no system can be guaranteed to be completely secure, we take reasonable technical and organisational measures to protect your information.</p>

<h2>7. Children&rsquo;s privacy</h2>
<p>Some students may be minors. Accounts for students are created and managed by the College as part of its legitimate educational function, and student data is processed for educational and administrative purposes only. Guardians may contact the College using the details below with any question about their child&rsquo;s information.</p>

<h2>8. Your choices and rights</h2>
<ul>
  <li>You may decline any device permission; the related feature will simply be unavailable.</li>
  <li>You may update your profile information through the Services or by contacting the College.</li>
  <li>You may request access to, correction of, or deletion of your personal information, subject to the College&rsquo;s legal and record-keeping obligations, by contacting us using the details below.</li>
</ul>

<h2>9. Changes to this Policy</h2>
<p>We may update this Policy from time to time. When we do, we will revise the &ldquo;Effective date&rdquo; above and publish the updated Policy on this page. Continued use of the Services after an update constitutes acceptance of the revised Policy.</p>

<h2>10. Contact us</h2>
<p>If you have any question about this Privacy Policy or about how your information is handled, please contact:</p>
<ul>
  <li><strong>Miah Jinnah Alam Degree College</strong></li>
  <li>Shailkupa, Jhenaidah, Bangladesh</li>
  <li>Email: <a href="mailto:info@mjadc.ac.bd">info@mjadc.ac.bd</a></li>
  <li>Website: <a href="https://www.mjadc.ac.bd">www.mjadc.ac.bd</a></li>
</ul>', NULL)
ON DUPLICATE KEY UPDATE title = VALUES(title), content = VALUES(content);
