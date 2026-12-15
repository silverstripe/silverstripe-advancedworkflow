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

## Review stages

Each review stage assigns reviewers, notifies them, and then waits for them to approve or reject the content. Approved
content moves on to the next stage. Rejected content follows the rejection path.

![A review stage in the visual builder](_images/advancedworkflow-visual-builder-stage.png)

- To start a new workflow, select *Add your first review stage*. The builder creates the standard steps for the stage
  and a rejection path, all connected for you.
- To add another stage, select *Add a review stage*. You can also add a stage between two existing stages.
- To remove a stage and its steps, use the remove button on the stage card.
- To publish content automatically once the last stage approves it, select *Add "publish when approved"*.
- To email the author once the last stage approves their content, select *Add "email the author when approved"*. This
  adds a step that assigns the workflow to the author, followed by a notification email.

Notification emails the builder adds come with a subject and message already written: reviewers are told the content
is waiting for their review, and the author is told it has been approved. Both include a link to the content in the
CMS. Select the notification step to change the wording. A notification step with an empty message sends no email.

When nothing follows a stage, its approval reads "If approved → End of workflow": approving the content at that stage
finishes the workflow as approved. Where an approval leads to the first step of another stage, the builder names the
stage, for example "Stage 2: Assign reviewers".

### Adding optional steps to a stage

Use *Add to this stage* on a stage card to add optional steps, such as a notification email. To take an optional step
out again, use the remove button next to it.

A step marked as waiting for a decision is where the workflow stops until someone approves or rejects the content.

## Editing a step

Select any step to see its settings on the right. Depending on the type of step, you can change:

- its title
- who it is assigned to (search for users and groups by name)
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
