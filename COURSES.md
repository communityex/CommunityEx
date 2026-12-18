# Courses

CommunityEx includes a self-hosted course directory, enrollment, lesson quizzes and personal completion certificates. Courses are free. There is no checkout, subscription or payment integration.

## Publish a course

1. As an administrator, open **Courses → New course** and save a draft. Choose a title, summary and audience.
2. Add a module, then add lessons to it. Write each lesson in the forum editor and save it. Order numbers sort from lowest to highest. The oldest item goes first when numbers match.
3. For a quiz, open **Lesson and quiz → Add question**. Supply two to four distinct choices, select the correct one and save. Set the pass mark on the lesson. Each lesson supports up to 40 enabled questions.
4. Open **View course** to review the outline and lesson material. Disabled modules and lessons stay out of this view.
5. In **Manage course**, change the status to **Published** and save. At least one enabled lesson must belong to an enabled module.

The public outline includes course and module titles, the summary, lesson titles and quiz requirements. A visitor must sign in and enroll to read lessons. The other audiences limit the entire course to members, one selected member group, or administrators. Administrators can inspect drafts and archived courses.

## Learn and complete

Open a course, choose **Enroll in course** and start learning. **My courses** shows the courses available to the signed-in learner. A learner can open lessons in any order and return to the first unfinished one from the overview.

A lesson without a quiz has a **Mark lesson complete** button. For quizzes, answer every question and submit. The server calculates the percentage of correct answers, rounded down to the nearest whole percent. The default pass mark is 80%. Learners may retry until they pass. The interface reports an overall score and keeps the answer key on the server. It stores the last score, number of attempts and timestamps for each learner and lesson version. It does not store individual responses.

Once all current lessons are complete, choose **View certificate** on the overview. Use the browser’s print command to print it or save it as a PDF. A certificate is a personal record of completion on this site. It has no public verification link and conveys no third-party accreditation.

## Revise or retire material

Return a course to **Draft** before editing the module list, lessons or quizzes. Draft and archived states pause learner access and grading. **Archived** keeps course material and progress for later restoration. Changing an audience or removing a learner from a group also removes access immediately, including any certificate.

Changing a lesson body, its pass mark or its active quiz requires a fresh pass on that lesson after republication. Other lessons retain their progress. Disabling a lesson removes it from completion requirements. Reordering lessons or changing their titles preserves existing completion. The certificate is computed from the current requirements, so adding required material can make it unavailable until learners finish that material.

The administrator review page displays the total number enrolled. Administrators do not receive individual quiz responses. Only the signed-in learner can retrieve their own certificate.

## Test locally

With PHP CLI and the normal CommunityEx test dependencies, run `php CourseTests.php` from the release directory. The suite creates a disposable SQLite database and a loopback server. It covers authoring, invalid revisions, restricted audiences, learner isolation, grading, material changes and certificate access.
