---
title: Building workflows with the visual builder
---
# Building workflows with the visual builder

The *Visual builder* tab shows a workflow as a series of **review stages**, so you can build and change a workflow
without wiring up each action and transition by hand.

You need the "Create workflow" permission to use the visual builder. See
[workflow users and permissions](workflow-permissions.md).

## Opening the visual builder

1. Select *Workflows* in the left-hand navigation menu.
1. Select the workflow you want to change, or create a new one. You can build a new workflow before saving it for the
   first time.
1. Select the *Visual builder* tab.

While the workflow loads, the builder shows "Loading workflow…". If it can't be loaded, the builder shows a message
explaining why (for example, that you don't have permission to edit the workflow) and a *Try again* button.

The builder can only show workflows made of review stages. If a workflow has steps that don't fit, for example one
built on the *Main* tab where a step leads to two different places, the builder explains what doesn't fit and shows
the workflow read-only. Change that workflow on the *Main* tab instead.

## Review stages

Each review stage assigns reviewers, notifies them, and then waits for them to approve or reject the content. Approved
content moves on to the next stage. Rejected content follows the rejection path.

![A review stage in the visual builder](_images/advancedworkflow-visual-builder-stage.png)

- To start a new workflow, select *Add your first review stage*. The builder creates the standard steps for the stage
  and a rejection path, all connected for you.
- To add another stage, select *Add a review stage*. You can also add a stage between two existing stages. New
  stages always go before "publish when approved", so content is only published once every stage has approved it.
- To remove a stage and its steps, use the remove button on the stage card. If workflows in progress are waiting at
  one of its steps, the builder asks you to confirm first: saving deletes those workflows. You need the "Delete
  workflow" permission to remove steps that have already been saved. A workflow always keeps at least one review
  stage, so the last one has no remove button.
- To publish content automatically once the last stage approves it, select *Add "publish when approved"*.
- To email the author once the last stage approves their content, select *Add "email the author when approved"*. This
  adds a step that assigns the workflow to the author, followed by a notification email.

Notification emails the builder adds come with a subject and message already written: reviewers are told the content
is waiting for their review, and the author is told it has been approved. Both include a link to the content in the
CMS. Select the notification step to change the wording. A notification step with an empty message sends no email.

The builder doesn't set a sender for these emails, so they come from the site's default email address. If your site
has no default address, the builder marks the *From address* as required on each notification step you add or change,
and the workflow can't be saved until those steps have one. Those steps say "Needs a From address" in the stage list
until you add one. Notification steps you leave as they are keep saving without one.

When nothing follows a stage, its approval reads "If approved → End of workflow": approving the content at that stage
finishes the workflow as approved. Where an approval leads to the first step of another stage, the builder names the
stage, for example "Stage 2: Assign reviewers".

### Adding optional steps to a stage

If you removed a stage's *Assign reviewers* or *Notify reviewers* step, use *Add to this stage:* on the stage card to
add it back. To take one of those steps out, use the remove button next to it.

A step marked as "Waits for a decision" is where the workflow stops until someone approves or rejects the content.

## Editing a step

Select any step to see its settings on the right. Depending on the type of step, you can change:

- its title
- who it is assigned to (search for users and groups by name; use the arrow keys to move through the results and
  *Enter* to pick one)
- the notification email's subject, sender and message
- whether reviewers can edit or comment on the content
- what happens after the step (where approval and rejection lead)

![Settings for an "assign reviewers" step](_images/advancedworkflow-visual-builder-step.png)

Steps that belong to a review stage are connected automatically, so you add and remove them from the stage card rather
than from the step's settings.

## Other sections

- **When approved**: steps that run after the final approval, for example telling the author their content was
  approved.
- **Rejection path**: steps that run when content is rejected.
- **Other steps**: steps that sit outside the review stages. Use *Add an advanced step* to add one, such as setting a
  property or unpublishing the content, and choose what happens after it in its settings.

## Saving

Select the workflow's *Save* button to save your changes in the visual builder along with the rest of the workflow.
Like any other unsaved change, the CMS warns you if you try to leave the workflow before saving them.

The visual builder and the *Main* tab edit the same workflow. After you save, the *Actions* and *Transitions* lists on
the *Main* tab show your changes, and changes made on the *Main* tab appear in the visual builder the next time it
loads. Steps that were set up on the *Main* tab, including custom steps added by your developers, keep their own type
and settings when you save in the visual builder.

If the workflow's steps were changed somewhere else after the visual builder loaded them, for example on the *Main*
tab, your builder changes are not saved, so they can't overwrite those changes. Reload the workflow and make your
changes again.

If the builder's changes can't be saved, for example because a notification step needs a *From address* or you don't
have permission to remove a step, the CMS shows why and **nothing in that save is stored**, including changes to the
title or anything else on the *Main* tab. Your builder changes are still on screen, so fix the problem and save again.
