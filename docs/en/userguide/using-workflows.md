---
title: Using workflows
---
# Using workflows

## Requesting publication (authors)

Depending on the specific permissions content authors have, authors may only have the ability to create or edit content
and to request publication, but not to actually publish content - making it publicly viewable - themselves.

- **Content Author - Non-admin**: To request publication, press the "Apply for Approval" button (or equivalent,
 depending on how your workflow has been setup) in the same bottom menu of the Editing Pane.
- **Content Publisher - Admin**: You will be asked to add a comment about your edits. This comment will become a part of the audit trail for your content, and we recommend adding this information.
However, it is not enforced, and you can safely proceed while leaving this field blank.

Depending on how your workflow is setup, users and/or groups configured with "approval" permissions will be alerted via
email. They are able to login to the CMS and see your page as a pending approval request when they view the Workflow
lefthand navigation menu item in the CMS. The publisher will then need to review your request and publish it.

## Approving and publishing content (publishers)

Depending on the setup of workflow, Content Publishers may receive an e-mail when Content Authors have requested
publication. Publishers then select the 'Workflow' navigation item to view a report of pending items and by selecting
one from the list, are able to access the approval step. In the following screen, the drop-down menu will display the
next approval step based on the workflow for this page. Publishers are also able to enter in comments here, detailing
their approval or cancel/deny the approval, if necessary.

## The workflow status panel

Your site may show a workflow status panel at the top of the page editing screen. When it does, the panel replaces
the workflow buttons at the bottom of the editing pane, and you start, approve and reject workflows from the panel.

### Workflow status

The panel shows where the page is in its workflow:

![The workflow status panel waiting for approval](_images/advancedworkflow-status-panel.png)

- **In Progress**: the workflow is moving to its next step.
- **Awaiting approval**: the workflow is waiting for someone to approve or reject the page.
- **Complete**: the workflow approved the page, and it is ready to publish.
- **Rejected**: someone rejected the changes. The tracker marks the stage that rejected them.
- **Cancelled**: the workflow was cancelled before it finished.
- **Finished without approval**: the workflow ended without anyone approving or rejecting the page.
- **Needs a new approval**: the page, or content that belongs to it, changed after it was approved. Workflows that
  finished before the panel was turned on also show this, so pages approved back then need to be submitted again.
- **Published**: the approved changes have been published.

The step tracker shows "Submitted", then one step for each stage where someone approves or rejects, then the outcome
("Approved" or "Rejected"). Steps that run by themselves, such as assigning reviewers, sending emails and publishing,
are not shown. If the panel is narrow, only the current stage, a rejected stage and the outcome are labelled; point
at a step to see its name. Once a workflow has finished, stages it never reached, such as later stages after a
rejection, are marked "Not reached". Screen readers announce every step and whether it is completed, current, still to
come or not reached.

While the workflow is running, users who can view its details also see who it is assigned to. When several people or
groups are assigned, the first one is shown.

![The workflow status panel once the workflow is complete](_images/advancedworkflow-status-panel-complete.png)

### Starting, approving and rejecting

- To request approval, select *Submit for review* in the panel, or the button text your workflow sets.
- To approve or reject, select the matching button in the panel. Rejection buttons are shown in red.
- To add a comment, select *Comment* before you select a button. *Comment* only appears when the current step allows
  comments. Comments are optional and become part of the page's workflow history.
- You can also approve, reject and comment from *View Details*.

Unsaved changes to the page are saved when you submit it for review, and when you approve or reject it if you are
allowed to edit the page.

When a workflow has finished, the panel offers to start a new one. After a rejection it reads "Made the requested
changes? Submit the content again:", and after the page changed since its approval it explains that the page needs a
new approval.

The red rejection buttons and the rejected stage in the tracker depend on the workflow recording which buttons reject
the content. Workflows built in the visual builder always do. For a workflow built on the *Main* tab, an administrator
can set this in each transition's *Decision* field.

### Workflow details

Select *View Details* to see who the workflow is assigned to, its progress, the latest feedback and recent activity.
*View Details* is only shown to users who can view the workflow, such as the people assigned to it and the person who
started it, so authors can read why their changes were rejected. The activity lists the 10 most recent finished
steps, including automatic ones such as assigning reviewers and sending emails, each credited to the person whose action
ran it. Press *Escape* or the close button to close the details and return to the panel.

![The workflow details drawer](_images/advancedworkflow-status-panel-details.png)

### Publishing after approval

Once a workflow has approved a page, anyone who can normally publish the page can publish it. If the page, or content
that belongs to it such as content blocks or files, changes after the approval, the page needs a new approval before
it can be published.
