import { __, sprintf } from '@wordpress/i18n';
import { createRoot } from 'react-dom/client';
import { useState, useEffect } from 'react';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { DEFAULT_DATE_FORMAT, API_URL, PLUGIN_API_URL, PLUGIN_SETTINGS, formatDateWithTooltip, formatCurrency } from '../shared/constants';
import { ErrorsRow, BorderedBox, ActionRow, CustomDisabled, AppWrap, LabelWpStyled, ReactDatePickerStyledWrap, AsyncSelectWpStyled, SelectWpStyled } from '../shared/styled_elements';
import { TextControl, Tooltip, Spinner, Button, Flex, FlexItem, FlexBlock, Notice, SelectControl, __experimentalHeading as Heading, Icon, Modal } from '@wordpress/components';
import { warning } from '@wordpress/icons';
import ManageStatusModal from './ManageStatusModal';
import DatePicker from 'react-datepicker';
import styled from 'styled-components';
import { fetchTiers, fetchMemberships, updateMembership, fetchMemberInfo, fetchMdpPersons } from '../shared/services/api';
import he from 'he';
import moment from 'moment-timezone';
import { CreateRenewalOrderModal, getRenewalOrderAction } from './create_renewal_order';
import MembershipActionsDropdown from '../shared/components/MembershipActionsDropdown';
import MembershipBundleDetails from './MembershipBundleDetails';
import MembershipBundleBadge from './MembershipBundleBadge';
import AddToMembershipBundleModal from './AddToMembershipBundleModal';
import AdminNoticeStack from '../shared/components/AdminNoticeStack';
import ManageMembership from './manage_membership.js';

export const EditWrap = styled.div`
	max-width: 1000px;
`;

// Renewal-cycle glyph with a dollar sign inside the ring: no icon in @wordpress/icons or
// Dashicons combines "payment" and "recurring". Both shapes are drawn as filled vector paths
// (not a <text> element — that failed to render reliably at icon size). This plugin has no
// existing custom icon set (checked wicket-wp-memberships and wicket-wp-base-plugin's Font
// Awesome, PHP-only).
const AutoRenewIcon = () => (
	<svg width="26" height="26" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" fill="none" style={{ verticalAlign: 'middle', marginTop: '-7px' }}>
		<g transform="translate(12 12) scale(0.8) translate(-12 -12)">
			<path
				d="M17.65 6.35A7.95 7.95 0 0012 4a8 8 0 00-8 8h2a6 6 0 016-6 5.96 5.96 0 014.24 1.76L14 10h6V4l-2.35 2.35zM12 20a5.96 5.96 0 01-4.24-1.76L10 16H4v6l2.35-2.35A7.95 7.95 0 0012 22a8 8 0 008-8h-2a6 6 0 01-6 6z"
				fill="#9496BD"
			/>
		</g>
		<g transform="translate(12 12) scale(1.0) translate(-12 -12)">
			<path
				d="M12.5 15.75v.85a.5.5 0 01-1 0v-.83c-.6-.1-1.15-.35-1.56-.75a.5.5 0 01.7-.72c.36.35.9.55 1.36.55.7 0 1.25-.34 1.25-.86 0-.45-.32-.68-1.24-.93-1.13-.3-2.06-.68-2.06-1.83 0-.9.68-1.5 1.55-1.67v-.81a.5.5 0 011 0v.79c.48.09.9.3 1.24.6a.5.5 0 01-.66.75 1.7 1.7 0 00-1.08-.39c-.63 0-1.1.32-1.1.78 0 .43.4.62 1.28.87 1.16.32 2.02.73 2.02 1.9 0 .95-.71 1.55-1.7 1.7z"
				fill="#5749DB"
				stroke="#5749DB"
				strokeWidth="0.35"
			/>
		</g>
	</svg>
);

const MarginedFlex = styled(Flex)`
	margin-top: 15px;
`;

const WhiteBorderedBox = styled(BorderedBox)`
  background: #fff;
`;

const MembershipTable = styled.div`
  margin-top: 20px;

  .membership_details {
    background: #F6F7F7;

    td {
      padding: 15px;
    }
  }

  td {
    vertical-align: middle;
  }

  .billing_table {
    margin-top: 15px;

    thead {
      th {
        background: #F0F0F1;
      }
    }
  }
`;

const SeatsBox = styled.div`
  border: 1px solid #949494;
  display: flex;

  .box {
    flex: 1;
    background: white;
    padding: 11px 15px;
    font-size: 13px;
    color: #50575E;

    strong {
      margin-left: 3px;
    }

    &.disabled {
      background: #e1e1e1;
    }
  }
`;

const RecordTopInfo = styled.div`
  background: #F0F6FC;
  margin-top: 15px;
  padding: 15px;
  font-size: 14px;
`;

// Shimmering placeholder bar shown while memberInfo (and any filtered label/value) is still loading,
// so the header doesn't flash default text before the real, possibly-filtered content arrives.
const SkeletonText = styled.span`
  display: inline-block;
  width: ${(props) => props.width || '80px'};
  height: 1em;
  vertical-align: middle;
  border-radius: 3px;
  background: linear-gradient(90deg, #e0e0e0 25%, #eeeeee 50%, #e0e0e0 75%);
  background-size: 200% 100%;
  animation: wicket-mship-skeleton-loading 1.2s ease-in-out infinite;

  @keyframes wicket-mship-skeleton-loading {
    0% { background-position: 200% 0; }
    100% { background-position: -200% 0; }
  }

  @media (prefers-reduced-motion: reduce) {
    animation: none;
  }
`;

const MemberEdit = ({ memberType, recordId, membershipUuid, individualMemberEditUrl }) => {

	const renewalTypeOptions = [
		{ label: __('Inherited from Tier', 'wicket-memberships'), value: 'inherited' },
		{ label: __('Sequential Logic', 'wicket-memberships'), value: 'sequential_logic' },
		{ label: __('Renewal Form Flow', 'wicket-memberships'), value: 'form_flow' },
		{ label: __('Subscription Renewal', 'wicket-memberships'), value: 'subscription' },
		{ label: __('Current Tier', 'wicket-memberships'), value: 'current_tier' }
	];

  const [isLoading, setIsLoading] = useState(true);

  const [wpPagesOptions, setWpPagesOptions] = useState([]); // { id, name }
  const [wpTierOptions, setWpTierOptions] = useState([]); // { id, name }
  const [memberInfo, setMemberInfo] = useState(null);
  const [memberInfoError, setMemberInfoError] = useState(false);
  const [memberships, setMemberships] = useState([]);
  const [membershipOwnerOptions, setMembershipOwnerOptions] = useState([]);
  const [isManageStatusModalOpen, setIsManageStatusModalOpen] = useState(false);
  const [manageStatusTarget, setManageStatusTarget] = useState({ postId: null, currentStatus: '' });
  const [pageNotices, setPageNotices] = useState([]);

  const addPageNotice = (notice) => setPageNotices((prev) => [...prev, notice]);
  const dismissPageNotice = (id) => setPageNotices((prev) => prev.filter((n) => n.id !== id));

  const loadMembershipOwnerOptions = (inputValue, callback) => {
    if (  inputValue.length < 3 ) { return; }

    fetchMdpPersons({ term: inputValue })
      .then((response) => {
        const options = response.map((person) => {
          return {
            label: `${person.full_name} (${person.id}) — ${person.primary_email_address}`,
            value: person.id
          };
        });

        callback(options);
      })
      .catch((error) => {
        console.error(error);
      });
  };

  const openManageStatusModal = (membershipIndex) => {
    setManageStatusTarget({
      postId: memberships[membershipIndex].data.membership_post_id,
      currentStatus: memberships[membershipIndex].data.membership_status,
    });
    setIsManageStatusModalOpen(true);
  }

  const closeManageStatusModal = () => {
    setIsManageStatusModalOpen(false);
  }

  const handleStatusUpdated = (postId, newStatus, responseData) => {
    setMemberships(
      memberships.map((m) => {
        if (m.ID == postId) {
          m.data.membership_status = newStatus;
          // The response dates are MDP calendar days; end them at MDP end of day, as the server does.
          const statusMdpTimezone = PLUGIN_SETTINGS.WICKET_MSHIP_MDP_TIMEZONE || 'UTC';
          m.data.membership_ends_at = moment.tz(responseData.membership_ends_at, statusMdpTimezone).endOf('day').toISOString();
          m.data.membership_expires_at = moment.tz(responseData.membership_expires_at, statusMdpTimezone).endOf('day').toISOString();
          m.updatedNow = true;
        }
        return m;
      })
    );
  }

  const getMemberships = () => {
    setIsLoading(true);

    fetchMemberships(recordId)
      .then((response) => {
        console.log(response);

        let tempMembershipOwnerOptions = [];

        // add addtional properties to each membership
        response.forEach((membership) => {
          membership.showRow = false;

          // if membershipUuid exists, set showRow to true
          if ( membershipUuid && membership.data.membership_wicket_uuid == membershipUuid ) {
            membership.showRow = true;
          }

          membership.updatingNow = false;
          membership.updateResult = '';

          console.log('mship ID' + membership.ID);

          // set renewal type
          if ( membership.data.renewal_type === 'form_flow' || ( /*membership.data.renewal_type === undefined &&*/ [0, false].indexOf(membership.data.membership_next_tier_form_page_id) === -1 )) {
            membership.data.renewalType = 'form_flow';
          }
          console.log('renewal_type' + membership.data.renewalType);
          if ( membership.data.renewal_type === 'sequential_logic' || ( /*membership.data.renewal_type === undefined &&*/ [0, false].indexOf(membership.data.membership_next_tier_id) === -1 && membership.data.membership_tier_post_id != membership.data.membership_next_tier_id)) {
            membership.data.renewalType = 'sequential_logic';
          }
          console.log('renewal_type' + membership.data.renewalType);
          if ( membership.data.renewal_type === 'subscription' ||  ['', 0, false].indexOf(membership.data.membership_next_tier_subscription_renewal) === -1 ) {
            membership.data.renewalType = 'subscription';
          }
          console.log('renewal_type' + membership.data.renewalType);
          if ( membership.data.renewal_type === 'current_tier' || ( /*membership.data.renewal_type === undefined &&*/ [0, false].indexOf(membership.data.membership_next_tier_id) === -1 && membership.data.membership_tier_post_id == membership.data.membership_next_tier_id && (! ['', 0, false].indexOf(membership.data.membership_next_tier_subscription_renewal) === -1))) {
            membership.data.renewalType = 'current_tier';
          }
          console.log('renewal_type' + membership.data.renewalType);

          if( membership.data.renewal_type === undefined || membership.data.renewal_type === 'inherited')  {
            if( membership.data.renewalType !== undefined) {
              membership.data.tierRenewalType = membership.data.renewalType;
            }
            membership.data.renewalType = 'inherited';
          }
          console.log('renewal_type' + membership.data.renewalType);
          if( membership.data.tierRenewalType === undefined ) {
            membership.data.tierRenewalType = 'current_tier';
          }
          console.log('tierRenewalType' + membership.data.tierRenewalType);
          // The dropdown edits renewalType live; renewal actions follow the saved value.
          membership.savedRenewalType = membership.data.renewalType;

          // Set initial membership owner options
          tempMembershipOwnerOptions.push({
            label: membership.data.user_name,
            value: membership.data.membership_user_uuid
          });
        });

        setMembershipOwnerOptions(tempMembershipOwnerOptions);
        setMemberships(response);
        setIsLoading(false);
      }).catch((error) => {
        console.error(error);
      });
  }

  // Fetch Local WP Pages (via plugin endpoint so pages with visibility
  // restrictions from plugins like WP Private Content Plus are still listed)
  const getLocalWpPages = () => {
		apiFetch({ path: `${PLUGIN_API_URL}/wp_pages_all` }).then((pages) => {
			let options = pages.map((page) => {
				const decodedTitle = he.decode(page.title.rendered);
				return {
					label: `${decodedTitle} | ID: ${page.id}`,
					value: page.id
				}
			});

			setWpPagesOptions(options);
		});
  }

	// Fetch Local Membership Tiers Posts
  const getWpTierOptions = () => {

    fetchTiers()
      .then((tiers) => {
        let options = tiers.map((tier) => {
          const decodedTitle = he.decode(tier.title.rendered);
          return {
            label: `${decodedTitle} | ID: ${tier.id}`,
            value: tier.id
          }
        });
  
        setWpTierOptions(options);
      })
      .catch((error) => {
        console.error(error);
      });
  }

  useEffect(() => {
    getMemberInfo();
    getMemberships();
    getLocalWpPages();
    getWpTierOptions();
  }, []);


  const handleUpdateMembership = (event) => {
    event.preventDefault();
    // get all form data and send it to the API
    const form = event.target;
    const formData = new FormData(form);
    const data = {};
    const membershipId = form.dataset.membershipId;

    if ( memberships.find((m) => m.ID == membershipId).updatingNow ) {
      return;
    }

    // Get the membership object to access React state values
    const membership = memberships.find((m) => m.ID == membershipId);

    for (let [key, value] of formData.entries()) {
      data[key] = value;
    }

    // DateTime fields: use values from React state to preserve time and timezone
    // Form fields only capture YMD, but React state has full ISO 8601 datetime with time and TZ
    const dateTimeFields = ['membership_starts_at', 'membership_ends_at', 'membership_expires_at'];
    dateTimeFields.forEach((field) => {
      if (membership.data[field]) {
        data[field] = membership.data[field];
      }
    });

    // remove empty values
    Object.keys(data).forEach((key) => {
      if (data[key] === '') {
        delete data[key];
      }
    });

    // set updating flag
    setMemberships(
      memberships.map((m) => {
        if (m.ID == membershipId) {
          m.updatingNow = true;
        }
        return m;
      })
    );

    console.log("Updating with");
    console.log(data);

    updateMembership(membershipId, data)
      .then((response) => {
        console.log(response);
        let updateMessage = '';

        if (response.success) {
          updateMessage = response.success;
        } else {
          updateMessage = response.error;
        }

        // set updating flag
        setMemberships(
          memberships.map((m) => {
            if (m.ID == membershipId) {
              m.updatingNow = false;
              m.updateResult = updateMessage;
              if (response.success) {
                m.savedRenewalType = m.data.renewalType;
              }
            }
            return m;
          })
        );
      })
      .catch((error) => {
        console.log(error);
      });
  }

  // Helper: Convert ISO string to MDP timezone date for date picker display
  const getDatePickerValue = (isoString) => {
    if (!isoString) return null;
    const mdpTimezone = PLUGIN_SETTINGS.WICKET_MSHIP_MDP_TIMEZONE || 'UTC';
    const mdpMoment = moment.tz(isoString, mdpTimezone);
    return new Date(mdpMoment.year(), mdpMoment.month(), mdpMoment.date());
  };

  // Helper: Convert a date picker Date to UTC ISO string in the MDP timezone.
  // Start date stays at start-of-day; end/expiry dates are stored at end-of-day.
  const convertDateForField = (dateValue, field) => {
    if (!dateValue) return dateValue;
    const mdpTimezone = PLUGIN_SETTINGS.WICKET_MSHIP_MDP_TIMEZONE || 'UTC';
    const mdpDate = moment.tz([dateValue.getFullYear(), dateValue.getMonth(), dateValue.getDate()], mdpTimezone);
    if (['membership_ends_at', 'membership_expires_at'].includes(field)) {
      mdpDate.endOf('day');
    } else {
      mdpDate.startOf('day');
    }
    // Convert to UTC and return ISO string
    return mdpDate.utc().toISOString();
  };

  // on membership field change
  const handleMembershipFieldChange = (membershipId, field, value) => {
    console.log('handleMembershipFieldChange');
    console.log(membershipId, field, value);
    
    // DateTime fields: convert Date object to UTC ISO string (field-specific day boundary)
    const dateTimeFields = ['membership_starts_at', 'membership_ends_at', 'membership_expires_at'];
    const processedValue = dateTimeFields.includes(field) ? convertDateForField(value, field) : value;
    
    setMemberships(
      memberships.map((m) => {
        if (m.ID == membershipId) {
          m.data[field] = processedValue;
        }
        return m;
      })
    );
  }

  const getMemberInfo = () => {
    fetchMemberInfo(recordId)
      .then((response) => {
        setMemberInfo(response);
      })
      .catch((error) => {
        console.error(error);
        // memberInfo stays null on failure, so mark the error explicitly to stop the skeletons rendering forever.
        setMemberInfoError(true);
      });
  }

  // get org name
  // this is no longer used and can be removed - org name comes from memberInfo now
  const getOrgName = () => {
    if (memberType !== 'organization' || memberships.length === 0 ) {
      return '';
    }

    return memberships[0].data.org_name;
  }

  // get individual user name
  const getIndividualName = () => {
    if (memberType !== 'individual' || memberships.length === 0 ) {
      return '';
    }

    return memberships[0].data.user_name;
  }

  // get Unassigned seats count
  const getUnassignedSeats = (membership) => {
    if (memberType !== 'organization') {
      return 0;
    }

    // check if the max_assignments and active_assignments_count are numbers
    if (isNaN(parseInt(membership.max_assignments)) || isNaN(parseInt(membership.active_assignments_count))) {
      return 0;
    }

    return parseInt(membership.max_assignments) - parseInt(membership.active_assignments_count);
  }

  const getNextPaymentDate = (subscription)  => {
    if( subscription.next_payment_date == "1970-01-01" ) {
      return "N/A"
    }   else {
      return subscription.next_payment_date
    }
  }

  console.log('MEMBERSHIPS', memberships);

	return (
		<AppWrap>
			<div className="wrap" >
				<h1 className="wp-heading-inline">
					{memberType === 'individual' ? __('Individual Members', 'wicket-memberships') : __('Organization Members', 'wicket-memberships')}
				</h1>
				<hr className="wp-header-end"></hr>

        <AdminNoticeStack notices={pageNotices} />

        <EditWrap>
          <WhiteBorderedBox>
            <Flex
              align='end'
              justify='start'
              gap={5}
              direction={[
                'column',
                'row'
              ]}
            >
              <FlexBlock>
                <Heading
                  level={3}
                >
                  {memberType === 'individual' ? getIndividualName() : memberInfo === null ? (memberInfoError ? '-' : <SkeletonText width="200px" />) : memberInfo.org_name}
                </Heading>
              </FlexBlock>
              <FlexItem>
                <Flex gap={3}>
                  {memberType === 'individual' && (
                    <CustomDisabled
                      isDisabled={memberInfo === null || !memberInfo.switch_to_url}
                    >
                      <Button
                        variant='secondary'
                        href={memberInfo === null || !memberInfo.switch_to_url ? '' : memberInfo.switch_to_url.replaceAll("&amp;", "&")}
                      >
                        <Icon icon='update' />&nbsp;
                        {__('Switch to', 'wicket-memberships')}
                      </Button>
                    </CustomDisabled>
                  )}
                  <CustomDisabled
                    isDisabled={memberInfo === null}
                  >
                    <Button
                      variant='secondary'
                      href={memberInfo === null ? '' : memberInfo.mdp_link}
                      target='_blank'
                    >
                      <Icon icon='external' />&nbsp;
                      {__('View in MDP', 'wicket-memberships')}
                    </Button>
                  </CustomDisabled>
                </Flex>
              </FlexItem>
            </Flex>
            <RecordTopInfo>
              <Flex
                align='end'
                justify='start'
                gap={10}
                direction={[
                  'column',
                  'row'
                ]}
              >
                {memberType === 'individual' &&
                  <>
                    <FlexItem>
                      <strong>{__('Email:', 'wicket-memberships')}</strong> {memberInfo === null ? (memberInfoError ? '-' : <SkeletonText />) : memberInfo.data}
                    </FlexItem>
                    <FlexItem>
                      <strong>{memberInfo === null ? (memberInfoError ? '-' : <SkeletonText width="140px" />) : memberInfo.identifying_number_label}</strong> {memberInfo === null ? (memberInfoError ? '-' : <SkeletonText width="40px" />) : memberInfo.identifying_number}
                    </FlexItem>
                  </>
                }
                {memberType === 'organization' &&
                  <>
                    <FlexItem>
                      <strong>{__('Location:', 'wicket-memberships')}</strong> {memberInfo === null ? (memberInfoError ? '-' : <SkeletonText />) : memberInfo.data}
                    </FlexItem>
                    <FlexItem>
                      <strong>{memberInfo === null ? (memberInfoError ? '-' : <SkeletonText width="140px" />) : memberInfo.identifying_number_label}</strong> {memberInfo === null ? (memberInfoError ? '-' : <SkeletonText width="40px" />) : memberInfo.identifying_number}
                    </FlexItem>
                  </>
                }
              </Flex>
            </RecordTopInfo>
          </WhiteBorderedBox>

          {isLoading && <Spinner />}
          {!isLoading && memberships.length === 0 && (
            <WhiteBorderedBox>
              {__('No membership records found.', 'wicket-memberships')}
            </WhiteBorderedBox>
          )}

          {!isLoading && memberships.length > 0 && (
            <WhiteBorderedBox>
              <Flex
                align='end'
                justify='start'
                gap={5}
                direction={[
                  'column',
                  'row'
                ]}
              >
                <FlexBlock>
                  <Heading
                    level={4}
                    weight='300'
                  >
                    {__('Membership Records', 'wicket-memberships')}
                  </Heading>
                </FlexBlock>
              </Flex>
              {/* Membership List */}
              <MembershipTable>
                <table className="widefat" cellSpacing="0">
                  <thead>
                    <tr>
                      <th className="manage-column column-columnname" scope="col">
                        {__('Membership Tier', 'wicket-memberships')}
                      </th>
                      <th className="manage-column column-columnname" scope="col">
                        {__('ID', 'wicket-memberships')}
                      </th>
                      <th className="manage-column column-columnname" scope="col">
                        {__('Status', 'wicket-memberships')}
                      </th>
                      <th className="manage-column column-columnname" scope="col">
                        {__('Start Date', 'wicket-memberships')}
                      </th>
                      <th className="manage-column column-columnname" scope="col">
                        {__('End Date', 'wicket-memberships')}
                      </th>
                      <th className="manage-column column-columnname" scope="col">
                        {__('Exp. Date', 'wicket-memberships')}
                      </th>
                      <th className='check-column'></th>
                    </tr>
                  </thead>
                  <tbody>
                    {memberships.map((membership, index) => (
                      <React.Fragment key={index}>
                        <tr
                          // className='alternate'
                        >
                          <td className="column-columnname">
                            {membership.data.membership_tier_name}
                            {membership.is_membership_bundle && (
                              <MembershipBundleBadge bundleName={membership.bundle_name} />
                            )}
                            {membership.subscription?.is_autorenewing && (
                              <>
                                {' '}
                                <Tooltip
                                  text={__('This membership subscription will automatically renew via automatic payment. This value is cached and may take a few minutes to update after a change.', 'wicket-memberships')}
                                >
                                  <span><AutoRenewIcon /></span>
                                </Tooltip>
                              </>
                            )}
                          </td>
                          <td className="column-columnname">
                            {membership.ID}
                            {membership.mdp_link_collision && (
                              <Tooltip
                                text={__(
                                  'This membership was created but could not be linked to its MDP record — the WordPress ID was already claimed by a different MDP record. Contact an administrator.',
                                  'wicket-memberships'
                                )}
                              >
                                <span style={{ display: 'inline-block', marginLeft: '4px', verticalAlign: 'middle' }}>
                                  <Icon icon={warning} style={{ fill: '#cc1818' }} size={18} />
                                </span>
                              </Tooltip>
                            )}
                          </td>
                          <td className="column-columnname">
                            {membership.data.membership_status}
                          </td>
                          <td className="column-columnname">
                            { formatDateWithTooltip(membership.data.membership_starts_at) }
                          </td>
                          <td className="column-columnname">
                            { formatDateWithTooltip(membership.data.membership_ends_at) }
                          </td>
                          <td className="column-columnname">
                            { formatDateWithTooltip(membership.data.membership_expires_at) }
                          </td>
                          <td>
                            <Button
                              variant='primary'
                              icon={membership.showRow ? 'minus' : 'plus-alt2'}
                              onClick={() => {
                                membership.showRow = !membership.showRow;
                                setMemberships([...memberships]);
                              }}
                            >
                            </Button>
                          </td>
                        </tr>
                        {/* Membership Details */}
                        <tr
                          className='membership_details'
                          style={{ display: membership.showRow ? 'table-row' : 'none' }}
                        >
                          <td colSpan={7} >
                            {membership.is_membership_bundle ? (
                              <MembershipBundleDetails
                                membership={membership}
                                onSuccess={(result) => {
                                  const noticeId = `member-removed-${Date.now()}`;
                                  const memberUrl = individualMemberEditUrl && result.personUuid
                                    ? addQueryArgs(individualMemberEditUrl, { id: result.personUuid })
                                    : null;
                                  addPageNotice({
                                    id: noticeId,
                                    status: result.status || "success",
                                    message: result.message ?? result,
                                    action: memberUrl
                                      ? { label: __("View membership", "wicket-memberships"), onClick: () => window.location.assign(memberUrl) }
                                      : undefined,
                                    onDismiss: () => dismissPageNotice(noticeId),
                                  });
                                  getMemberships();
                                }}
                              />
                            ) : (<>
                            {membership.subscription.id !== undefined &&
                            <Flex
                              align='end'
                              justify='start'
                              gap={6}
                              direction={[
                                'column',
                                'row'
                              ]}
                            >
                              <FlexBlock>
                                <Heading
                                  level={4}
                                  // weight='300'
                                >
                                  {__('Billing Info', 'wicket-memberships')}
                                </Heading>
                              </FlexBlock>
                              <FlexItem>
                                {__('Subscription:', 'wicket-memberships')}&nbsp;
                                <a
                                  target='_blank'
                                  href={membership.subscription.link}
                                >
                                  <strong>#{membership.subscription.id}</strong>
                                </a>
                              </FlexItem>
                              <FlexItem>
                                {__('Next Payment Date:', 'wicket-memberships')} <strong>{ getNextPaymentDate(membership.subscription) }</strong>
                              </FlexItem>
                            </Flex>
                            }

                            {/* Attached order information */}
                            {membership.order.id !== undefined &&
                            <table className="widefat billing_table" cellSpacing="0">
                              <thead>
                                <tr>
                                  <th className="manage-column column-columnname" scope="col">
                                    {__('Order Number', 'wicket-memberships')}
                                  </th>
                                  <th className="manage-column column-columnname" scope="col">
                                    {__('Order Date', 'wicket-memberships')}
                                  </th>
                                  <th className="manage-column column-columnname" scope="col">
                                    {__('Order Total', 'wicket-memberships')}
                                  </th>
                                  <th className="manage-column column-columnname" scope="col">
                                    {__('Order Status', 'wicket-memberships')}
                                  </th>
                                </tr>
                              </thead>
                              <tbody>
                                <tr>
                                  <td className="column-columnname">
                                    <a
                                      target='_blank'
                                      href={membership.order.link}
                                    >
                                      #{membership.order.id}
                                    </a>
                                  </td>
                                  <td className="column-columnname">
                                    { formatDateWithTooltip(membership.order.date_created) }
                                  </td>
                                  <td className="column-columnname">
                                    {formatCurrency(membership.order.total, membership.order.currency)}
                                  </td>
                                  <td className="column-columnname">
                                    {membership.order.status}
                                  </td>
                                </tr>
                              </tbody>
                            </table>
                            }

                            <Flex
                              align='normal'
                              justify='start'
                              gap={6}
                              direction={[
                                'column',
                                'row'
                              ]}
                            >
                              <BorderedBox style={{ flex: '1' }} >
                                <Flex
                                  align='end'
                                  justify='start'
                                  gap={6}
                                  direction={[
                                    'column',
                                    'row'
                                  ]}
                                >
                                  <FlexBlock style={{ flex: '1' }} >
                                    <TextControl
                                      label={__('Membership Status', 'wicket-memberships')}
                                      disabled={true}
                                      __nextHasNoMarginBottom={true}
                                      value={membership.data.membership_status}
                                    />
                                  </FlexBlock>
                                  <FlexItem >
                                    <Button
                                      variant='secondary'
                                      onClick={() => {
                                        openManageStatusModal(index);
                                      }}
                                    >
                                      {__('Manage Status', 'wicket-memberships')}
                                    </Button>
                                  </FlexItem>
                                </Flex>
                              </BorderedBox>

                              <MembershipActionsDropdown
                                actions={[
                                  getRenewalOrderAction(membership, () => {
                                    membership.isRenewalModalOpen = true;
                                    setMemberships([...memberships]);
                                  }),
                                  {
                                    label: __('Add to Membership Bundle', 'wicket-memberships'),
                                    onClick: () => {
                                      membership.isAddToBundleOpen = true;
                                      setMemberships([...memberships]);
                                    },
                                  },
                                ]}
                              />

                              <CreateRenewalOrderModal
                                membership={membership}
                                isOpen={!!membership.isRenewalModalOpen}
                                onClose={() => {
                                  membership.isRenewalModalOpen = false;
                                  setMemberships([...memberships]);
                                }}
                              />

                              <AddToMembershipBundleModal
                                isOpen={!!membership.isAddToBundleOpen}
                                membershipPostId={membership.data.membership_post_id}
                                tierPostId={membership.data.membership_tier_post_id}
                                tierName={membership.data.membership_tier_name}
                                onRequestClose={() => {
                                  membership.isAddToBundleOpen = false;
                                  setMemberships([...memberships]);
                                }}
                                onSuccess={() => {
                                  membership.isAddToBundleOpen = false;
                                  getMemberships();
                                }}
                              />

                              <ManageMembership membership={membership} />
                            </Flex>

                            <BorderedBox>
                              {/* Membership update form */}
                              {membership.updateResult.length > 0 && (
                                <ErrorsRow>
                                  <Notice
                                    isDismissible={true}
                                    onDismiss={() => {
                                      setMemberships(
                                        memberships.map((m) => {
                                          if (m.ID == membership.ID) {
                                            m.updateResult = '';
                                          }
                                          return m;
                                        })
                                      );
                                    }}
                                    status="info">{membership.updateResult}</Notice>
                                </ErrorsRow>
                              )}
                              <form
                                data-membership-id={membership.ID}
                                onSubmit={handleUpdateMembership}
                              >
                                <Flex
                                  align='end'
                                  justify='start'
                                  gap={6}
                                  direction={[
                                    'column',
                                    'row'
                                  ]}
                                >
                                  <FlexBlock>
                                    <LabelWpStyled htmlFor="membership_starts_at">
                                      {__('Start Date', 'wicket-memberships')}
                                    </LabelWpStyled>
                                    <ReactDatePickerStyledWrap>
                                      <DatePicker
                                        aria-label={__('Start Date', 'wicket-memberships')}
                                        name='membership_starts_at'
                                        dateFormat={DEFAULT_DATE_FORMAT}
                                        showMonthDropdown
                                        showYearDropdown
                                        dropdownMode="select"
                                        selected={ getDatePickerValue(membership.data.membership_starts_at) }
                                        onChange={(value) => {
                                          handleMembershipFieldChange(membership.ID, 'membership_starts_at', value);
                                        }}
                                      />
                                    </ReactDatePickerStyledWrap>
                                  </FlexBlock>
                                  <FlexBlock>
                                    <LabelWpStyled htmlFor="membership_ends_at">
                                      {__('End Date', 'wicket-memberships')}
                                    </LabelWpStyled>
                                    <ReactDatePickerStyledWrap>
                                      <DatePicker
                                        aria-label={__('End Date', 'wicket-memberships')}
                                        name='membership_ends_at'
                                        dateFormat={DEFAULT_DATE_FORMAT}
                                        showMonthDropdown
                                        showYearDropdown
                                        dropdownMode="select"
                                        selected={ getDatePickerValue(membership.data.membership_ends_at) }
                                        onChange={(value) => {
                                          handleMembershipFieldChange(membership.ID, 'membership_ends_at', value);
                                        }}
                                      />
                                    </ReactDatePickerStyledWrap>
                                  </FlexBlock>
                                  <FlexBlock>
                                    <LabelWpStyled htmlFor="membership_expires_at">
                                      {__('Expiration Date', 'wicket-memberships')}
                                    </LabelWpStyled>
                                    <ReactDatePickerStyledWrap>
                                      <DatePicker
                                        aria-label={__('Expiration Date', 'wicket-memberships')}
                                        name='membership_expires_at'
                                        dateFormat={DEFAULT_DATE_FORMAT}
                                        showMonthDropdown
                                        showYearDropdown
                                        dropdownMode="select"
                                        selected={ getDatePickerValue(membership.data.membership_expires_at) }
                                        onChange={(value) => {
                                          handleMembershipFieldChange(membership.ID, 'membership_expires_at', value);
                                        }}
                                      />
                                    </ReactDatePickerStyledWrap>
                                  </FlexBlock>
                                </Flex>
                                <MarginedFlex>
                                  <FlexBlock>
                                    <LabelWpStyled htmlFor="renewal_type">
                                      {__('Renewal Type', 'wicket-memberships')}
                                    </LabelWpStyled>
                                    <SelectWpStyled
                                      id="renewal_type"
                                      classNamePrefix="select"
                                      name='renewal_type'
                                      value={(() => {
                                        return renewalTypeOptions.find(option => option.value == membership.data.renewalType);
                                      })()}
                                      options={renewalTypeOptions}
                                      onChange={(selected) => {
                                        handleMembershipFieldChange(membership.ID, 'renewalType', selected.value);
                                      }}
                                    />

                                { (membership.data.renewalType === 'inherited' && membership.data.tierRenewalType !== undefined ) &&
                                    <FlexItem  style={{ marginTop: '5px' }} >
                                      <small>
                                        {__('Inherited Renewal Type: ', 'wicket-memberships')} <strong>{ (renewalTypeOptions.find(option => option.value == membership.data.tierRenewalType)).label }</strong>
                                      </small>
                                    </FlexItem>
                                }

                                  </FlexBlock>
                                </MarginedFlex>

                                {/* Sequential Logic - Form Flow */}
                                {membership.data.renewalType === 'form_flow' &&
                                  <MarginedFlex>
                                    <FlexBlock>
                                      <LabelWpStyled htmlFor="next_tier_form_page_id">
                                        {__('Form Page', 'wicket-memberships')}
                                      </LabelWpStyled>
                                      <SelectWpStyled
                                        id="next_tier_form_page_id"
                                        name="next_tier_form_page_id"
                                        classNamePrefix="select"
                                        value={wpPagesOptions.find(option => option.value == membership.data.membership_next_tier_form_page_id)}
                                        isClearable={false}
                                        isSearchable={true}
                                        options={wpPagesOptions}
                                        onChange={(selected) => {
                                          handleMembershipFieldChange(membership.ID, 'membership_next_tier_form_page_id', selected.value);
                                        }}
                                      />
                                    </FlexBlock>
                                  </MarginedFlex>
                                }

                                {/* Sequential Logic - Tier ID */}
                                {membership.data.renewalType === 'sequential_logic' &&
                                  <MarginedFlex>
                                    <FlexBlock>
                                      <LabelWpStyled htmlFor="next_tier_id">
                                        {__('Sequential Tier', 'wicket-memberships')}
                                      </LabelWpStyled>
                                      <SelectWpStyled
                                        id="next_tier_id"
                                        name="next_tier_id"
                                        classNamePrefix="select"
                                        value={wpTierOptions.find(option => option.value == membership.data.membership_next_tier_id)}
                                        isClearable={false}
                                        isSearchable={true}
                                        options={wpTierOptions}
                                        onChange={(selected) => {
                                          handleMembershipFieldChange(membership.ID, 'membership_next_tier_id', selected.value);
                                        }}
                                      />
                                    </FlexBlock>
                                  </MarginedFlex>
                                }

                                {memberType === 'organization' && (
                                  <MarginedFlex
                                    align='start'
                                    justify='start'
                                    gap={6}
                                    direction={[
                                      'column',
                                      'row'
                                    ]}
                                    style={{
                                      marginBottom: '30px'
                                    }}
                                  >
                                    <FlexBlock
                                      style={{
                                        flexGrow: 2
                                      }}
                                    >
                                      <LabelWpStyled
                                        style={{ height: '20px' }}
                                      >
                                        {__('Seats', 'wicket-memberships')}
                                      </LabelWpStyled>
                                      <SeatsBox>
                                        <div className='box disabled'>
                                          {__('Total Seats:', 'wicket-memberships')}
                                          <strong>{membership.max_assignments}</strong>
                                        </div>
                                        <div className='box'>
                                          {__('Assigned Seats:', 'wicket-memberships')}
                                          <strong>{membership.active_assignments_count}</strong>
                                        </div>
                                        <div className='box'>
                                          {__('Unassigned:', 'wicket-memberships')}
                                          <strong>{getUnassignedSeats(membership)}</strong>
                                        </div>
                                      </SeatsBox>
                                      <div style={{ marginTop: '10px' }} >
                                        <Button
                                          href={membership.mdp_membership_link}
                                          target='_blank'
                                          variant='link'
                                        >
                                          {__('Manage Seats in MDP', 'wicket-memberships')}
                                        </Button>
                                        &nbsp;<Icon icon='external' style={{ color: 'var(--wp-admin-theme-color)' }} />
                                      </div>
                                    </FlexBlock>
                                    <FlexBlock>
                                      <Flex>
                                        <LabelWpStyled style={{ height: '20px' }} >
                                          {__('Membership Owner', 'wicket-memberships')}&nbsp;
                                          <Tooltip
                                            text="Represents the Customer responsible for managing and Renewing the Organization Membership."
                                          >
                                            <div><Icon icon='info' /></div>
                                          </Tooltip>
                                        </LabelWpStyled>
                                        <FlexItem>
                                          <Button
                                            href={(membership.switch_to_url || '').replaceAll("&amp;", "&")}
                                            variant='link'
                                            style={{ textTransform: 'initial', marginLeft: '20px' }}
                                          >
                                            {__('Switch to', 'wicket-memberships')}
                                          </Button>
                                          &nbsp;<Icon icon='update' style={{ color: 'var(--wp-admin-theme-color)' }} />
                                        </FlexItem>
                                      </Flex>
                                      <AsyncSelectWpStyled
                                        id="membership_owner_id"
                                        classNamePrefix="select"
                                        name="new_owner_uuid"
                                        value={membershipOwnerOptions.find(option => option.value === membership.data.membership_user_uuid)}
                                        defaultOptions={membershipOwnerOptions}
                                        loadOptions={loadMembershipOwnerOptions}
                                        isClearable={false}
                                        isSearchable={true}
                                        // isLoading={wcProductOptions.length === 0}
                                        onChange={selected => {
                                          handleMembershipFieldChange(membership.ID, 'membership_user_uuid', selected.value);
                                        }}
                                      />

                                      <div style={{ marginTop: '10px' }} >
                                        <Button
                                          href={membership.mdp_person_link}
                                          target='_blank'
                                          variant='link'
                                        >
                                          {__('View in MDP', 'wicket-memberships')}
                                        </Button>
                                        &nbsp;<Icon icon='external' style={{ color: 'var(--wp-admin-theme-color)' }} />
                                      </div>
                                    </FlexBlock>
                                  </MarginedFlex>
                                )}

                                <MarginedFlex
                                  align='end'
                                  justify='start'
                                  gap={6}
                                  direction={[
                                    'column',
                                    'row'
                                  ]}
                                >
                                  <FlexItem>
                                    <Button
                                      variant='primary'
                                      type='submit'
                                      disabled={membership.updatingNow || membership.updatedNow || membership.data.membership_status.toLowerCase() == 'cancelled'}
                                      isBusy={membership.updatingNow}
                                    >
                                      {__('Update Membership', 'wicket-memberships')}
                                    </Button>
                                  </FlexItem>
                                </MarginedFlex>
                              </form>
                            </BorderedBox>
                            </>)}
                          </td>
                        </tr>
                      </React.Fragment>
                    ))}
                  </tbody>
                </table>
              </MembershipTable>
            </WhiteBorderedBox>
          )}
        </EditWrap>
			</div>

			{/* "Manage Status" Modal */}
			<ManageStatusModal
				isOpen={ isManageStatusModalOpen }
				onClose={ closeManageStatusModal }
				membershipPostId={ manageStatusTarget.postId }
				currentStatus={ manageStatusTarget.currentStatus }
				onStatusUpdated={ handleStatusUpdated }
			/>

		</AppWrap>
	);
};

const app = document.getElementById('edit_member');
if (app) {
	createRoot(app).render(<MemberEdit {...app.dataset} />);
}
